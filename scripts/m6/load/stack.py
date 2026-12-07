"""Local, disposable Compose lifecycle for the S2 drills."""
import base64
import json
import os
from pathlib import Path
import re
import secrets
import shlex
import signal
import subprocess
import tarfile
import tempfile
import time

ROOT = Path(__file__).resolve().parents[3]
LOAD_DIR = Path(__file__).resolve().parent
DOCKER = ["docker", "--host", "unix:///var/run/docker.sock"]
ROLES = ("BOOTSTRAP", "RUNTIME", "MIGRATION", "OPERATOR", "BACKUP", "WORKER",
         "DRAFT_WORKER", "FIXTURE", "ORACLE")
VOLUMES = {"postgres", "media", "backup-repository", "backup-control", "backup-status"}
MIB = 1024**2
LOAD_WORKERS = 4
# Every measured service shares the same two host CPUs, so per-service quotas above 2 vCPU in total
# (the low-weight backup repository) still compete inside a 2 vCPU host.
CPUSET = os.environ.get("KUFANG_M6_CPUSET", "4,5")

# Each production-test worker and its heartbeat can retain both marker
# connections. schedule:work, schedule:run and the tick share the worker login.
# Leave one spare per busy login beyond those sessions and the eight FPM children.
LOAD_CONNECTION_LIMITS = {
    "kufang_runtime": 8 + 1,
    "kufang_worker_runtime": 2 * LOAD_WORKERS + 3 + 1,
    "kufang_draft_worker": 2 * LOAD_WORKERS + 1,
    "kufang_operator": 1,
    "kufang_migration": 0,  # The load fixture migrates before applying these limits.
    "kufang_backup": 1,
}
RELEASE_CONNECTION_LIMITS = {
    "kufang_runtime": 14,
    "kufang_worker_runtime": 8,
    "kufang_draft_worker": 6,
    "kufang_operator": 2,
    "kufang_migration": 1,
    "kufang_backup": 1,
}


def run(argv, *, env=None, timeout=120, **kwargs):
    options = {"env": env, "check": True, "timeout": timeout}
    options.update(kwargs)
    return subprocess.run(argv, **options)


def revision(ref):
    return run(["git", "rev-parse", "--verify", ref + "^{commit}"], cwd=ROOT,
               capture_output=True, text=True).stdout.strip()


def image_context_entry(member, destination):
    member = tarfile.data_filter(member, destination)
    # The build runs in a private directory even when the caller uses umask 077.
    # The sealed image still needs its directory paths traversable by www-data.
    return member.replace(mode=0o755) if member.isdir() else member


def limits(memory, backup, *, load_ingress=False):
    if memory not in (1536, 3072):
        raise ValueError("Unsupported S2 memory envelope")
    if memory == 1536:
        envelope = {"db": (384, .75), "app": (640, .75), "worker": (320, .375),
                    "scheduler": (192, .125)}
    else:
        # D-074: the backup repository is a low-weight extra service, as in the deployed overlay. It does
        # not take a fixed CPU slice from the app; the shared cpuset bounds the whole stack at 2 vCPU.
        envelope = {"db": (384, .75), "app": (1312, .875),
                    "worker": (992, .25), "scheduler": (256, .125),
                    **({"backup-repository": (128, .25)} if backup else {})}
    if load_ingress:
        memory, cpu = envelope["app"]
        envelope["load-ingress"] = (32, .0625)
        envelope["app"] = (memory - 32, cpu - .0625)
    return envelope


class Stack:
    def __init__(self, temp, mode, memory=1536, backup=False, *, load_ingress=False, media_scale=False):
        if load_ingress and mode != "load":
            raise ValueError("The synthetic ingress is only for the load fixture")
        self.path = Path(temp)
        prefix = "kufang2-mscale-" if media_scale else "kufang2-m6-s2-"
        self.project = prefix + secrets.token_hex(5) + "-disposable"
        port_block = "8350" if media_scale else os.environ.get("KUFANG_M6_PORT_BLOCK", "8310")
        if not media_scale and port_block not in ("8310", "8340"):
            raise ValueError("Use the M6 S2 or integration port block")
        self.port_base = int(port_block)
        self.port = self.port_base + (0 if mode == "load" else 4)
        self.origin = f"http://127.0.0.1:{self.port}"
        self.backup = backup
        self.load_ingress = load_ingress
        self.envelope = limits(memory, backup, load_ingress=load_ingress)
        # Avoid inheriting any project's credentials, profiles, or remote Docker endpoint.
        self.env = {k: v for k, v in os.environ.items() if k in
                    {"PATH", "HOME", "USER", "LOGNAME", "LANG", "LC_ALL", "TERM", "XDG_RUNTIME_DIR"}}
        self.env.update(
            KUFANG_STACK=self.project, KUFANG_DISPOSABLE="1", P3B_PROFILE="production-test",
            KUFANG_P3A_TEST_HOOKS="1", KUFANG_APP_ENV="production",
            KUFANG_APP_KEY="base64:" + base64.b64encode(secrets.token_bytes(32)).decode(),
            KUFANG_CURSOR_KEY_HEX=secrets.token_hex(32), KUFANG_PUBLIC_ORIGIN=self.origin,
            KUFANG_NETWORK_PREFIX=f"10.234.{self.port % 256}", P3A_HTTP_PORT=str(self.port),
            P3A_DB_PORT=str(self.port + 1), KUFANG_PROXY_PORT=str(self.port + 2),
            KUFANG_TLS_PROXY_PORT=str(self.port + 3), KUFANG_BACKUP_WRITER_FILE=str(self.path / "writer.json"),
        )
        if self.load_ingress:
            ingress_config = self.path / "ingress.conf"
            ingress_config.write_bytes((LOAD_DIR / "ingress.conf").read_bytes())
            # The container runs as www-data even when the caller uses umask 077.
            ingress_config.chmod(0o644)
            self.env["KUFANG_M6_INGRESS_CONF"] = str(ingress_config.resolve())
        for role in ROLES:
            self.env[f"KUFANG_{role}_DB_PASSWORD"] = secrets.token_hex(32)
        self.secrets = self.path / "compose.env"
        self.secrets.write_text("".join(f"{k}={v}\n" for k, v in self.env.items()
                                        if k.startswith(("KUFANG_", "P3"))))
        self.secrets.chmod(0o600)
        self.override = self.path / "s2-compose.json"
        self.artifact = self.project + "-app"
        self.image_cache = os.environ.get("KUFANG_M6_IMAGE_CACHE")
        if self.image_cache and not re.fullmatch(r"kufang2-m6-[a-z0-9][a-z0-9_-]*", self.image_cache):
            raise ValueError("Use a local, M6-scoped image cache name")
        self.images = set()
        self.compose_files = None
        self.mode = mode
        self.docker_resources = False

    def check_memory(self):
        available = next(int(line.split()[1]) for line in Path("/proc/meminfo").read_text().splitlines()
                         if line.startswith("MemAvailable:"))
        if available < 1_048_576:
            raise RuntimeError("S2 requires at least 1 GiB MemAvailable before starting a stack")

    def docker(self, *args, **kwargs):
        return run([*DOCKER, *args], env=self.env, **kwargs)

    def build(self, ref, target):
        self.check_memory()
        ref = revision(ref)
        image = f"{self.artifact}:{ref[:12]}-{target}"
        if image in self.images:
            return image
        cache_tag = f"{self.image_cache}:{ref[:12]}-{target}" if self.image_cache else None
        if cache_tag:
            cached = self.docker("image", "inspect", cache_tag, check=False, capture_output=True, text=True)
            if cached.returncode == 0:
                config = json.loads(cached.stdout)[0]["Config"]
                if ((config.get("Labels") or {}).get("net.kufang.s2.revision") != ref
                        or f"P3B_PROFILE={target}" not in config.get("Env", [])):
                    raise RuntimeError("Cached image does not match the committed revision and build profile")
                self.docker("image", "tag", cache_tag, image)
                self.images.add(image)
                print(f"Reusing the verified local {target} build of {ref}", flush=True)
                return image
        with tempfile.TemporaryDirectory(dir=self.path) as temp:
            archive = Path(temp) / "source.tar"
            with archive.open("wb") as stream:
                run(["git", "archive", ref, "kufang"], cwd=ROOT, stdout=stream)
            with tarfile.open(archive) as stream:
                stream.extractall(temp, filter=image_context_entry)
            self.images.add(image)
            run([*DOCKER, "build", "--force-rm", "--memory=768m", "--memory-swap=768m",
                 "--cpu-quota=100000", "--target", target, "--tag", image, "--label",
                        f"net.kufang.s2.revision={ref}", "-f", f"{temp}/kufang/docker/Dockerfile",
                        f"{temp}/kufang"], env=self.env | {"DOCKER_BUILDKIT": "0"}, timeout=5400)
        if cache_tag:
            self.docker("image", "tag", image, cache_tag)
        return image

    def configure(self, image, overlay=None):
        if self.docker_resources and self.backup:
            raise RuntimeError("Backup lifecycle cannot switch release images")
        self.compose_files = [ROOT / "kufang/compose.yml", ROOT / "kufang/compose.disposable.yml"]
        if overlay:
            self.compose_files.append(Path(overlay).resolve())
        if self.load_ingress:
            self.compose_files.append(LOAD_DIR / "ingress.compose.yml")
        self.compose_files.append(self.override)
        services = {}
        for name, (memory, cpu) in self.envelope.items():
            cpu_limit = {"cpus": cpu}
            if self.load_ingress and name == "app":
                # Compose rounds fractional nanocpus such as 562500000. Set the exact CFS quota.
                cpu_limit = {"cpus": 0, "cpu_period": 100_000, "cpu_quota": int(cpu * 100_000)}
            services[name] = {"mem_limit": f"{memory}m", "memswap_limit": f"{memory}m", "cpuset": CPUSET,
                              **cpu_limit}
        for name in ("app", "worker", "scheduler", "migrate", "operator"):
            services.setdefault(name, {}).update(image=image, pull_policy="never")
        if self.load_ingress:
            services["load-ingress"].update(image=image, pull_policy="never")
        services["migrate"].update(mem_limit="384m", memswap_limit="384m", cpus=.5)
        services["scheduler"]["environment"] = {"VAPID_PUBLIC_KEY": "", "VAPID_PRIVATE_KEY": ""}
        if self.mode == "load":
            worker_numbers = " ".join(str(n) for n in range(1, LOAD_WORKERS + 1))
            services["worker"]["command"] = ["sh", "-ec", f"""
                workers=''
                for n in {worker_numbers}; do
                    /usr/local/bin/worker &
                    workers="$$workers $$!"
                done
                trap 'kill $$workers; wait' TERM INT
                wait
            """]
        if self.mode == "release":
            services["app"]["healthcheck"] = {"test": ["CMD", "php", "-r",
                "exit(str_contains((@get_headers('http://127.0.0.1:8320/up')[0] ?? ''), ' 200 ') ? 0 : 1);"]}
            # One-shot jobs get their own worker service container. A candidate has no host ingress.
            services["candidate"] = {
                "image": image, "profiles": ["candidate"], "pull_policy": "never",
                "user": "www-data", "init": True, "mem_limit": "640m", "memswap_limit": "640m",
                "cpus": .75, "volumes": ["media:/var/lib/kufang/private"],
                "environment": {"P3B_PROFILE": "production-test", "KUFANG_P3A_TEST_HOOKS": "1",
                                "KUFANG_DISPOSABLE": "1", "APP_ENV": "production",
                                "APP_KEY": self.env["KUFANG_APP_KEY"], "DB_HOST": "db",
                                "DB_USERNAME": "kufang_runtime",
                                "DB_PASSWORD": self.env["KUFANG_RUNTIME_DB_PASSWORD"],
                                "KUFANG_PUBLIC_ORIGIN": self.origin, "APP_URL": self.origin},
            }
        self.override.write_text(json.dumps({"services": services}))
        self.override.chmod(0o600)
        config = json.loads(self.compose("--profile", "*", "config", "--format", "json", capture_output=True).stdout)
        allowed = {"postgres", "media"} | (VOLUMES if self.backup else set())
        if not set(config["volumes"]).issubset(allowed):
            raise RuntimeError("Unexpected Compose volume key")
        if any(v.get("external") or v["name"] != f"{self.project}_{key}"
               for key, v in config["volumes"].items()):
            raise RuntimeError("S2 requires disposable project-scoped volumes")
        if any(n.get("external") or not n["name"].startswith(self.project + "_")
               for n in config.get("networks", {}).values()):
            raise RuntimeError("Unexpected Compose network")
        for service in config["services"].values():
            for port in service.get("ports", []):
                if (port.get("host_ip") != "127.0.0.1"
                        or int(port["published"]) not in range(self.port_base, self.port_base + 10)):
                    raise RuntimeError("Unexpected S2 port binding")
        if self.load_ingress:
            self.validate_load_ingress(config["services"])
        self.volume_names = {f"{self.project}_{key}" for key in config["volumes"]}

    def validate_load_ingress(self, services):
        app, ingress = services["app"], services["load-ingress"]
        peer = self.env["KUFANG_NETWORK_PREFIX"] + ".4"
        if (app.get("ports") or app["environment"].get("KUFANG_TRUSTED_PROXIES") != peer
                or set(ingress["networks"]) != {"default"}
                or ingress["networks"]["default"].get("ipv4_address") != peer):
            raise RuntimeError("S2 load requires an unpublished app and an exact disposable ingress peer")
        ports = ingress.get("ports", [])
        if len(ports) != 1 or (ports[0].get("host_ip"), int(ports[0]["published"]), ports[0]["target"],
                               ports[0].get("protocol")) != ("127.0.0.1", self.port, 8320, "tcp"):
            raise RuntimeError("Unexpected S2 load ingress port")

    def compose_argv(self, *args):
        spec = [part for path in self.compose_files for part in ("-f", str(path))]
        return [*DOCKER, "compose", "--env-file", str(self.secrets), "-p", self.project, *spec, *args]

    def compose(self, *args, **kwargs):
        return run(self.compose_argv(*args), env=self.env, **kwargs)

    def sql(self, sql, *, output=False, timeout=120):
        result = self.compose("exec", "-T", "db", "sh", "-ec",
                              'export PGPASSWORD="$POSTGRES_PASSWORD"; exec psql -XqAt -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"',
                              input="SET search_path=kufang,public;\n" + sql,
                              text=True, stdout=subprocess.PIPE if output else subprocess.DEVNULL,
                              timeout=timeout)
        return result.stdout.strip() if output else None

    def rows(self, query, *, timeout=120):
        result = self.sql("SELECT row_to_json(s) FROM (" + query + ") s;", output=True, timeout=timeout)
        return [json.loads(line) for line in result.splitlines()]

    def app_php(self, code, *args, service="app", input=None, timeout=120):
        return self.compose("exec", "-T", service, "php", "-r", code, "--", *args,
                            input=input, capture_output=True, timeout=timeout).stdout

    def start_database(self):
        self.check_memory()
        self.docker_resources = True
        self.compose("up", "-d", "--wait", "--no-build", "db", timeout=120)
        self.compose("exec", "-T", "db", "/kufang-db/bootstrap", text=True,
                     input="".join(self.env[f"KUFANG_{role}_DB_PASSWORD"] + "\n" for role in ROLES[1:]),
                     stdout=subprocess.DEVNULL)
        self.migrate()
        app_limits = LOAD_CONNECTION_LIMITS if self.mode == "load" else RELEASE_CONNECTION_LIMITS
        role_limits = app_limits | {"fixture_owner": 0, "oracle_reader": 0}
        self.sql("\n".join(f"ALTER ROLE {role} CONNECTION LIMIT {limit};"
                           for role, limit in role_limits.items()))

    def migrate(self):
        self.compose("run", "--rm", "--no-deps", "-T", "migrate")

    def start_app(self):
        services = ("app", "load-ingress") if self.load_ingress else ("app",)
        self.compose("up", "-d", "--wait", "--no-build", *services)

    def start_jobs(self):
        self.compose("up", "-d", "--no-build", "worker", "scheduler")

    def command(self, command, **kwargs):
        argv = [self.project if part == "{project}" else part for part in shlex.split(command)]
        return run(argv, cwd=ROOT, env=self.env, **kwargs)

    def down(self):
        if not self.docker_resources:
            return
        listed = self.docker("volume", "ls", "-q", "--filter",
                             f"label=com.docker.compose.project={self.project}",
                             text=True, capture_output=True).stdout.split()
        if not set(listed).issubset(self.volume_names):
            raise RuntimeError("Refusing cleanup with unexpected project volume")
        for name in listed:
            volume = json.loads(self.docker("volume", "inspect", name, capture_output=True).stdout)[0]
            labels = volume.get("Labels") or {}
            key = name.removeprefix(self.project + "_")
            if (labels.get("com.docker.compose.project") != self.project
                    or labels.get("com.docker.compose.volume") != key
                    or (key in {"postgres", "media"} and labels.get("net.kufang.disposable") != "1")):
                raise RuntimeError("Refusing cleanup with unexpected volume labels")
        self.compose("--profile", "*", "down", "--volumes", "--remove-orphans", "--timeout", "5")
        self.docker_resources = False

    def close(self):
        self.down()
        for tag in sorted(self.images | ({self.project + "-db:backup"} if self.backup else set())):
            if self.docker("image", "inspect", tag, check=False, capture_output=True).returncode == 0:
                self.docker("image", "rm", tag, stdout=subprocess.DEVNULL)

    def container(self, service):
        return self.compose("ps", "-q", service, capture_output=True, text=True).stdout.strip()


class Deadline:
    """Include fixture setup and reconciliation in the 100× per-run wall limit."""
    def __init__(self, seconds):
        self.seconds = seconds

    def __enter__(self):
        self.started = time.monotonic()
        if self.seconds:
            self.previous = signal.signal(signal.SIGALRM, self.expired)
            signal.setitimer(signal.ITIMER_REAL, self.seconds)
        return self

    def __exit__(self, *_):
        if self.seconds:
            signal.setitimer(signal.ITIMER_REAL, 0)
            signal.signal(signal.SIGALRM, self.previous)

    @staticmethod
    def expired(*_):
        raise TimeoutError("100× run exceeded its 2-hour wall limit")


def stop_signal(*_):
    raise KeyboardInterrupt
