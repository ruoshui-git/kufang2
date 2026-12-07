#!/usr/bin/env python3
"""Measure POSIX media checkpoints and scratch restore with 5,000 synthetic files."""
import argparse
import json
from pathlib import Path
import shutil
import signal
import sys
import tempfile
import time

sys.dont_write_bytecode = True
from provision import provision  # noqa: E402

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "load"))
from stack import ROOT, Stack, revision, run, stop_signal  # noqa: E402

TOOLS = Path(__file__).resolve().parent
ACTOR = "11111111-1111-4111-8111-111111111111"
FILE_BYTES = 512 * 1024
SEED_FILES = 5000
SEED_SCRIPT = r"""
for ($i = 0; $i < (int) $argv[1]; $i++) {
    $bytes = random_bytes((int) $argv[2]);
    $digest = hash('sha256', $bytes);
    $path = '/var/lib/kufang/private/'.$digest;
    if (file_put_contents($path, $bytes) !== strlen($bytes)) {
        exit(1);
    }
    echo $digest, "\n";
}
"""


def seed(stack, count):
    digests = stack.app_php(SEED_SCRIPT, str(count), str(FILE_BYTES), timeout=180).decode().splitlines()
    if len(digests) != count or len(set(digests)) != count:
        raise RuntimeError("fixture did not seed the requested distinct media files")
    stack.sql(f"""
        BEGIN;
        INSERT INTO kufang.account (id, login, password_hash) VALUES ('{ACTOR}', 'synthetic-scale', 'disabled')
        ON CONFLICT (id) DO NOTHING;
        CREATE TEMP TABLE scale_digests (digest kufang.sha256) ON COMMIT DROP;
        COPY scale_digests FROM STDIN;
{chr(10).join(digests)}
\\.
        INSERT INTO kufang.blob (digest, byte_length, media_type, created_at)
        SELECT digest, {FILE_BYTES}, 'application/octet-stream', clock_timestamp() FROM scale_digests;
        INSERT INTO kufang.staged_upload (id, actor_id, digest, expires_at)
        SELECT gen_random_uuid(), '{ACTOR}', digest, clock_timestamp() + interval '1 day' FROM scale_digests;
        COMMIT;
    """)


def recovery(stack, tool, *options, **kwargs):
    # The launcher scripts themselves use the Docker CLI. Keep the entire drill
    # on the same local daemon as the Compose stack and scratch cleanup.
    return run([str(TOOLS / tool), "--project", stack.project, *options],
               env=stack.env | {"DOCKER_HOST": "unix:///var/run/docker.sock"}, **kwargs)


def checkpoint(stack, action):
    start = time.monotonic()
    result = recovery(stack, "backup", action, capture_output=True, text=True, check=False, timeout=900)
    elapsed = time.monotonic() - start
    if not result.stdout.strip():
        raise RuntimeError(f"backup command did not return a proof (exit {result.returncode})")
    proof = json.loads(result.stdout)
    if result.returncode and result.stderr:
        print(result.stderr.strip(), file=sys.stderr)
    print(json.dumps({
        "action": action, "wallSeconds": round(elapsed, 3), "state": proof["state"],
        "entries": proof["media"].get("entries"), "copied": proof["media"].get("copied"),
        "scrubbed": proof["media"].get("scrubbed"), "scrubbedBytes": proof["media"].get("scrubbedBytes"),
        "rcloneCalls": proof["media"].get("rcloneCalls"), "barrierHeldMs": proof["checkpoint"]["barrierHeldMs"],
        "captureMethod": proof["checkpoint"]["method"],
    }), flush=True)
    if proof["checkpoint"]["barrierHeldMs"] > 2000:
        raise RuntimeError("checkpoint exceeded the writer barrier budget")
    return elapsed, proof


def require_verified(proof, total, *, copied=None):
    if (proof["state"] != "verified" or proof["media"]["entries"] != total
            or (copied is not None and proof["media"]["copied"] != copied)):
        raise RuntimeError("checkpoint did not verify the expected media inventory")


def restore(stack, reader, proof, total):
    scratch = stack.project.removesuffix("-disposable") + "-restore"
    marker = proof["checkpoint"]["id"]
    try:
        start = time.monotonic()
        result = recovery(stack, "restore", "--scratch", scratch, "--checkpoint", marker,
                          "--reader-file", str(reader), capture_output=True, text=True, timeout=900, check=False)
        if result.returncode:
            raise RuntimeError("scratch restore failed: " + result.stdout.strip())
        restored = json.loads(result.stdout)
        if restored["state"] != "verified" or restored["files"] != total:
            raise RuntimeError("scratch restore did not verify every media file")
        print(json.dumps({"action": "restore", "wallSeconds": round(time.monotonic() - start, 3),
                          "verifiedFiles": restored["files"]}), flush=True)
        recovery(stack, "backup", "release", restored["hold"])
    finally:
        for volume in ("postgres", "media", "status"):
            name = f"{scratch}-{volume}"
            inspected = stack.docker("volume", "inspect", "--format",
                                     '{{index .Labels "net.kufang.recovery-scratch"}}', name,
                                     check=False, capture_output=True, text=True)
            if inspected.returncode == 0 and inspected.stdout.strip() == scratch:
                stack.docker("volume", "rm", name, stdout=sys.stderr)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--revision", default="HEAD", help="committed application revision")
    args = parser.parse_args()
    signal.signal(signal.SIGTERM, stop_signal)
    with tempfile.TemporaryDirectory(prefix="kufang2-mscale-") as temp:
        stack = Stack(temp, "load", memory=3072, backup=True, media_scale=True)
        try:
            ref = revision(args.revision)
            image = stack.build(ref, "production-test")
            stack.env["KUFANG_BACKUP_BUILD"] = ref
            stack.configure(image, ROOT / "kufang/ops/backup/compose.yml")
            stack.compose("build", "db", timeout=1800)
            writer = Path(stack.env["KUFANG_BACKUP_WRITER_FILE"])
            reader = Path(temp) / "reader.json"
            provision(writer, stack.project + "-db:backup", "kufang2-mscale")
            shutil.copyfile(writer, reader)
            reader.chmod(0o600)
            stack.start_database()
            stack.start_app()
            repo = stack.container("backup-repository")
            caps = stack.docker("inspect", "--format",
                                "{{.HostConfig.NanoCpus}} {{.HostConfig.Memory}} {{.HostConfig.CpuShares}}",
                                repo, capture_output=True, text=True).stdout.split()
            if caps != ["250000000", "134217728", "2"]:
                raise RuntimeError("repository does not have the staging caps")
            seed(stack, SEED_FILES)
            print(json.dumps({"revision": ref, "seedFiles": SEED_FILES, "seedBytes": SEED_FILES * FILE_BYTES,
                              "repositoryCpu": 0.25, "repositoryMemoryMiB": 128, "repositoryCpuShares": 2}),
                  flush=True)
            start = time.monotonic()
            _elapsed, proof = checkpoint(stack, "bootstrap")
            attempts = 1
            while proof["state"] != "verified" and attempts < 6:
                if proof["archive"]["status"] != "verified" or proof["media"]["status"] != "failed":
                    raise RuntimeError("bootstrap failed outside media seeding")
                _elapsed, proof = checkpoint(stack, "checkpoint")
                attempts += 1
            require_verified(proof, SEED_FILES)
            print(json.dumps({"action": "seed-complete", "attempts": attempts,
                              "wallSeconds": round(time.monotonic() - start, 3)}), flush=True)
            total = SEED_FILES
            for added in (3, 4):
                seed(stack, added)
                total += added
                elapsed, proof = checkpoint(stack, "checkpoint")
                require_verified(proof, total, copied=added)
                if proof["media"]["scrubbedBytes"] != 64 * 1024 * 1024:
                    raise RuntimeError("seeded checkpoint did not scrub 64 MiB")
                if elapsed > 60:
                    raise RuntimeError("seeded checkpoint exceeded 60 seconds")
            restore(stack, reader, proof, total)
        finally:
            stack.close()


if __name__ == "__main__":
    main()
