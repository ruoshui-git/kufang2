"""Native app physical recovery drill. Use an isolated, empty disposable project."""

import argparse
import base64
import concurrent.futures
import hashlib
import http.client
import json
import os
import re
import secrets
import struct
import subprocess
import sys
import time
import uuid
import zlib
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import urlsplit

TOOLS = Path(__file__).resolve().parent
ADMIN_SQL = 'export PGPASSWORD="$POSTGRES_PASSWORD"; exec psql -XwqAt -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d kufang'
GATE_CLASS = 1345536257


def run(argv, *, data=None, timeout=180, env=None, check=True):
    child = subprocess.run(argv, input=data, capture_output=True, timeout=timeout, env=env, check=False)
    if check and child.returncode:
        detail = child.stderr.decode(errors="replace").strip()
        raise RuntimeError(f"{Path(argv[0]).name} failed with exit {child.returncode}\n{detail}")
    return child


def docker(*args, **kwargs):
    return run(["docker", *args], **kwargs)


def require(condition, description):
    if not condition:
        raise RuntimeError(description)


def identity():
    return str(uuid.uuid4())


def sha(data):
    return hashlib.sha256(data).hexdigest()


def png(color):
    def chunk(name, body):
        checksum = zlib.crc32(name + body)
        return struct.pack("!I", len(body)) + name + body + struct.pack("!I", checksum)
    return (
        b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack("!IIBBBBB", 2, 2, 8, 2, 0, 0, 0))
        + chunk(b"IDAT", zlib.compress((b"\0" + color * 2) * 2)) + chunk(b"IEND", b"")
    )


class Actor:
    def __init__(self):
        self.id = identity()
        self.session = secrets.token_bytes(32)
        self.csrf = secrets.token_bytes(32)

    def headers(self):
        session = base64.urlsafe_b64encode(self.session).decode().rstrip("=")
        csrf = base64.urlsafe_b64encode(self.csrf).decode().rstrip("=")
        return {"Cookie": f"kufang_session={session}", "X-CSRF-Token": csrf}

    def seed(self, label):
        return f"""
            INSERT INTO kufang.account (id,login,password_hash) VALUES ('{self.id}','synthetic-m6-{label}','disabled');
            INSERT INTO kufang.auth_session VALUES ('{sha(self.session)}','{self.id}',1,'{sha(self.csrf)}',
                                                    clock_timestamp() + interval '1 day');
        """


class Api:
    def __init__(self, origin):
        parsed = urlsplit(origin)
        if (parsed.scheme != "http" or parsed.hostname != "127.0.0.1" or parsed.port not in (*range(8300, 8310), *range(8340, 8350))
                or parsed.netloc != f"127.0.0.1:{parsed.port}" or parsed.path or parsed.query or parsed.fragment):
            raise ValueError("drill HTTP origin must use the S1 or integration loopback block")
        self.port = parsed.port
        self.origin = origin

    def dispatch(self, actor, route, key, data, headers):
        conn = http.client.HTTPConnection("127.0.0.1", self.port, timeout=25)
        if isinstance(data, dict):
            data = json.dumps(data, separators=(",", ":")).encode()
        fields = {"Origin": self.origin, "Content-Type": "application/json", **actor.headers()}
        if key:
            fields["Idempotency-Key"] = key
        fields.update(headers or {})
        try:
            conn.request("GET" if data is None else "POST", "/api/v1" + route, data, fields)
        except BaseException:
            conn.close()
            raise
        return conn

    def request(self, actor, route, key=None, data=None, *, headers=None):
        conn = self.dispatch(actor, route, key, data, headers)
        try:
            response = conn.getresponse()
            return response.status, dict((k.lower(), v) for k, v in response.getheaders()), response.read()
        finally:
            conn.close()

    def post(self, actor, route, key, body, *, replay=False, headers=None, expected_status=201):
        status, returned, content = self.request(actor, route, key, body, headers=headers)
        require(status == expected_status, f"native fixture POST {route} failed with {status}")
        require((returned.get("idempotency-replayed") == "true") == replay, f"unexpected replay for {route}")
        return json.loads(content)["data"]

    def upload(self, actor, data, key=None):
        return self.post(actor, "/uploads", key or identity(), data,
                         headers={"Content-Type": "image/png", "X-Content-Sha256": sha(data)})["uploadId"]


def service(project, name):
    ids = docker("ps", "-aq", "--filter", f"label=com.docker.compose.project={project}",
                 "--filter", f"label=com.docker.compose.service={name}",
                 "--filter", "label=com.docker.compose.oneoff=False").stdout.decode().splitlines()
    require(len(ids) == 1, f"expected exactly one synthetic {name} service")
    return json.loads(docker("inspect", ids[0]).stdout)[0]


def query(db, sql):
    return docker("exec", "-i", db, "sh", "-ec", ADMIN_SQL, data=sql.encode()).stdout.decode().strip()


def wait_for(predicate, description, seconds=30):
    until = time.monotonic() + seconds
    while time.monotonic() < until:
        if predicate():
            return
        time.sleep(.05)
    raise RuntimeError(description)


def gate_process(db, gate):
    process = subprocess.Popen(["docker", "exec", "-i", db, "sh", "-ec", ADMIN_SQL],
                               stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, text=True)
    process.stdin.write(f"SELECT pg_advisory_lock({GATE_CLASS}, {gate});\nSELECT 'closed';\n")
    process.stdin.flush()
    require(process.stdout.readline() == "\n" and process.stdout.readline() == "closed\n", "failed to close drill gate")
    return process


def open_gate(process, gate):
    if process.poll() is None:
        process.stdin.write(f"SELECT pg_advisory_unlock({GATE_CLASS}, {gate});\n")
        process.stdin.close()
        require(process.wait(timeout=10) == 0, "failed to release drill gate")



def gate_waiting(db, gate):
    return query(db, f"SELECT count(*) FROM pg_locks WHERE classid={GATE_CLASS} AND objid={gate} AND NOT granted;") == "1"


def lost_ack(db, source, actor, key, body, gate):
    holder = gate_process(db, gate)
    connection = None
    try:
        connection = source.dispatch(actor, "/receipts", key, body, {"X-P3A-Gate-After-Commit": str(gate)})
        wait_for(lambda: gate_waiting(db, gate), "lost-ack receipt never reached its post-commit gate", seconds=10)
    finally:
        if connection is not None:
            connection.close()
        open_gate(holder, gate)
    return source.post(actor, "/receipts", key, body, replay=True)

def line(item, qty, room, direction):
    return {"itemId": item, "entryUnit": "m6ea", "qty": str(qty), direction: room,
            "allocations": [{"lotId": None, "unitId": None, "qty": str(qty)}]}


def receipt(item, qty, room, upload):
    return {"lines": [line(item, qty, room, "to")],
            "evidence": [{"uploadId": upload, "filename": "synthetic.png", "required": True}]}


def seed(db, left, right, denied, rooms, item, member):
    require(query(db, "SELECT to_regnamespace('kufang_disposable') IS NOT NULL "
                      "AND NOT EXISTS (SELECT FROM kufang.event);") == "t", "drill requires an empty disposable source")
    sql = ["BEGIN;", left.seed("left"), right.seed("right"), denied.seed("denied")]
    for code, actor, room in zip(("WEST", "EAST"), (left, right), rooms, strict=True):
        temple = identity()
        sql.append(f"""
            INSERT INTO kufang.place (id,code,label,kind,storable) VALUES ('{temple}','{code}','Synthetic','temple',false);
            INSERT INTO kufang.place (id,parent_id,room_id,code,label,kind,storable,phase,live_at)
              VALUES ('{room}','{temple}','{room}','R','Synthetic','room',true,'live','2026-09-01T00:00:00Z');
            INSERT INTO kufang.capability
              SELECT '{actor.id}', name, NULL, 'direct' FROM unnest(ARRAY['catalog_read','read','receipt','attach','lend','settle','report']) name;
        """)
    sql.append(f"""
        INSERT INTO kufang.capability VALUES ('{denied.id}','catalog_read',NULL,'direct');
        INSERT INTO kufang.unit VALUES ('m6ea','Synthetic',0);
        INSERT INTO kufang.item (id,name,base_unit,tracking) VALUES ('{item}','Synthetic','m6ea','none');
        INSERT INTO kufang.item_code VALUES ('M6-CANARY','{item}',true);
        INSERT INTO kufang.member (id,display_name) VALUES ('{member}','Synthetic');
        COMMIT;
    """)
    query(db, "\n".join(sql))


def environment(container, names):
    values = dict(part.split("=", 1) for part in container["Config"]["Env"] if "=" in part)
    return {name: values[name] for name in names if name in values}


def launch_with_env(args, env, *, timeout=180):
    return docker(*args, env=os.environ | env, timeout=timeout)


def worker(job, worker_config, network, media, name):
    env = environment(worker_config, ("DB_CONNECTION", "DB_HOST", "DB_PORT", "DB_DATABASE", "DB_USERNAME", "DB_PASSWORD",
                                      "KUFANG_DRAFT_WORKER_DB_USERNAME", "KUFANG_DRAFT_WORKER_DB_PASSWORD",
                                      "APP_KEY", "P3B_PROFILE", "KUFANG_DISPOSABLE", "KUFANG_P3A_TEST_HOOKS"))
    launch_with_env(["run", "--rm", "--name", name, "--network", network, "--cpus", ".25", "--memory", "384m",
                     "--memory-swap", "384m", "--user", "www-data",
                     "--mount", f"type=volume,source={media},target=/var/lib/kufang/private",
                     *(item for key in env for item in ("--env", key)),
                     "--entrypoint", "php", worker_config["Image"], "artisan", "kufang:worker-once", job], env)


def start_scratch(source_db, source_app, scratch, api):
    network = scratch + "-network"
    # Physical recovery runs with no network. The recovered test app needs its
    # loopback-only verification port, which Docker suppresses on internal bridges.
    docker("network", "create", "--subnet", "10.234.131.0/24", "--opt",
           "com.docker.network.bridge.enable_ip_masquerade=false", network)
    postgres_dir = TOOLS.parents[2] / "kufang/docker/postgres"
    db_env = environment(source_db, ("POSTGRES_DB", "POSTGRES_USER", "POSTGRES_PASSWORD", "POSTGRES_INITDB_ARGS",
                                      "POSTGRES_HOST_AUTH_METHOD", "KUFANG_DISPOSABLE"))
    db_env["KUFANG_DB_SUBNET"] = "10.234.131.0/24"
    launch_with_env(["run", "-d", "--name", scratch + "-db", "--network", network, "--network-alias", "db",
                     "--cpus", ".5", "--memory", "384m", "--memory-swap", "384m",
                     "--mount", f"type=volume,source={scratch}-postgres,target=/var/lib/postgresql",
                     "--mount", f"type=bind,source={postgres_dir},target=/kufang-db,readonly",
                     *(item for key in db_env for item in ("--env", key)),
                     "--entrypoint", "/kufang-db/start", source_db["Image"]], db_env)
    wait_for(lambda: docker("exec", scratch + "-db", "pg_isready", "-q", check=False).returncode == 0,
             "scratch PostgreSQL did not start")
    app_env = environment(source_app, ("APP_KEY", "KUFANG_CURSOR_KEY_HEX", "DB_CONNECTION", "DB_HOST",
                                      "DB_PORT", "DB_DATABASE", "DB_USERNAME", "DB_PASSWORD", "P3B_PROFILE",
                                      "KUFANG_DISPOSABLE", "KUFANG_P3A_TEST_HOOKS", "APP_ENV", "SESSION_DRIVER"))
    app_env.update({key: api.origin for key in ("KUFANG_PUBLIC_ORIGIN", "APP_URL", "ASSET_URL")})
    launch_with_env(["run", "-d", "--name", scratch + "-app", "--network", network, "--cpus", ".75",
                     "--memory", "768m", "--memory-swap", "768m", "--user", "www-data",
                     "-p", f"127.0.0.1:{api.port}:8320",
                     "--mount", f"type=volume,source={scratch}-media,target=/var/lib/kufang/private",
                     *(item for key in app_env for item in ("--env", key)), source_app["Image"]], app_env)

    def web_ready():
        connection = http.client.HTTPConnection("127.0.0.1", api.port, timeout=1)
        try:
            connection.request("GET", "/ready")
            return connection.getresponse().status == 200
        except (OSError, http.client.HTTPException):
            return False
        finally:
            connection.close()
    wait_for(web_ready, "scratch app did not pass readiness")


def private_read(api, permitted, denied, route, resource_id, digest):
    present = api.request(permitted, route)
    hidden = api.request(denied, route)
    require(present[0] == 200 and sha(present[2]) == digest and hidden[0] == 404
            and digest.encode() not in hidden[2] and resource_id.encode() not in hidden[2],
            "restored private download authorization or digest differs")


def reconcile(db, expected_events, item, allocation, expected_stock, expected_jobs):
    sql = f"""
        SELECT json_build_object(
            'stock', (SELECT coalesce(jsonb_agg(jsonb_build_array(place_id, condition, lot_id, tracked_unit_id, qty)
                                        ORDER BY place_id, condition, lot_id, tracked_unit_id), '[]')
                    FROM kufang.holding WHERE item_id='{item}'),
            'legs', (SELECT coalesce(jsonb_agg(jsonb_build_array(d.event_id::text, d.line_no, d.allocation_no,
                                        h.place_id, h.item_id, h.condition, h.lot_id, h.tracked_unit_id, d.qty)
                                        ORDER BY d.event_id, d.line_no, d.allocation_no, d.holding_id), '[]')
                    FROM kufang.stock_delta d JOIN kufang.holding h ON h.id=d.holding_id),
            'prefixes', (SELECT coalesce(min(balance),0) >= 0 FROM
                (SELECT sum(qty) OVER (PARTITION BY holding_id ORDER BY effective_at,event_id) balance FROM kufang.stock_delta) e),
            'loan', (SELECT remaining FROM kufang.loan_allocation WHERE id='{allocation}'),
            'loanLegs', (SELECT sum(qty) FROM kufang.loan_delta),
            'receipts', (SELECT count(*) FROM kufang.request_receipt WHERE command IN ('POST /receipts','POST /loans','POST /settlements')),
            'events', (SELECT count(*) FROM kufang.event),
            'audits', (SELECT count(*) FROM kufang.audit WHERE action='post'),
            'jobs', (SELECT coalesce(jsonb_object_agg(state, number), '{{}}') FROM
                (SELECT state,count(*) number FROM kufang.outbox WHERE topic='thumbnail' GROUP BY state) stages)
        );
    """
    state = json.loads(query(db, sql))
    legs = [[str(event), 1, 1, place, item, "fit", None, None, qty]
            for event, (place, qty) in sorted(expected_events.items(), key=lambda entry: int(entry[0]))]
    stock = [[place, "fit", None, None, qty] for place, qty in sorted(expected_stock.items())]
    require(state["legs"] == legs and state["stock"] == stock and state["prefixes"],
            "restored ledger, holding, or prefix differs from the offered effect manifest")
    require(state["loan"] == 1 and state["loanLegs"] == 1, "restored open loan or custody effect differs")
    require(state["receipts"] == state["events"] == state["audits"] == len(expected_events), "durable effect count differs")
    require(state["jobs"] == expected_jobs, "native thumbnail intent disposition differs")


def restore(args, scratch, checkpoint, *, repo=None, promote=False, check=True):
    command = [str(TOOLS / "restore"), "--project", args.project, "--scratch", scratch,
               "--checkpoint", checkpoint["id"], "--reader-file", str(args.reader_file),
               "--target-time", checkpoint["cutoffAt"]]
    if promote:
        command.append("--synthetic-promote")
    environment = os.environ | ({"KUFANG_DRILL_REPOSITORY_VOLUME": repo} if repo else {})
    result = run(command, env=environment, timeout=360, check=False)
    try:
        proof = json.loads(result.stdout)
    except ValueError as error:
        detail = result.stderr.decode(errors="replace").strip()
        raise RuntimeError(f"restore returned no proof (exit {result.returncode})\n{detail}") from error
    require(bool(result.returncode) != check, f"unexpected {proof.get('phase')} recovery result")
    return proof


def cleanup(name):
    docker("rm", "-f", name + "-app", name + "-db", check=False)
    docker("network", "rm", name + "-network", check=False)
    docker("volume", "rm", *(f"{name}-{kind}" for kind in ("postgres", "media", "status")), check=False)


def fault_clone(source, name, image, reader, mode, selector, *, repair=False):
    if not repair:
        docker("volume", "create", "--label", f"net.kufang.recovery-fixture={source}", name)
    docker("run", "--rm", "--name", name + "-copy", "--network", "none", "--cpus", ".25", "--memory", "256m",
           "--mount", f"type=volume,source={source}_backup-repository,target=/source,readonly",
           "--mount", f"type=volume,source={name},target=/var/lib/kufang-backup-repository",
           "--mount", f"type=bind,source={reader},target=/run/secrets/key.json,readonly",
           "--entrypoint", "python3", image, "-c",
           """
import pathlib, subprocess, sys, tempfile
sys.path.insert(0, '/opt/kufang-backup')
from settings import private_settings, media_config
from media import object_key
root = pathlib.Path('/var/lib/kufang-backup-repository')
mode, value, action = sys.argv[1:]
if action == 'remove':
    subprocess.run(['cp', '-a', '/source/.', str(root)], check=True)
if mode == 'archive':
    source = pathlib.Path('/source')
    matches = list((source / 'db/archive').rglob(value + '-*'))
    if len(matches) != 1:
        raise SystemExit('Missing unique fixture WAL segment')
    destination = root / matches[0].relative_to(source)
    if action == 'remove':
        destination.unlink()
    else:
        subprocess.run(['cp', '-a', str(matches[0]), str(destination)], check=True)
else:
    data = private_settings('/run/secrets/key.json')
    if data['type'] != 'posix':
        raise SystemExit('Fault injection requires isolated POSIX repository')
    with tempfile.NamedTemporaryFile() as config, tempfile.NamedTemporaryFile() as original:
        config.write(media_config(data).encode())
        config.flush()
        original.write(media_config(data).replace(str(root / 'media'), '/source/media').encode())
        original.flush()
        target = 'media:' + object_key(value)
        command = ['rclone', '--config', config.name]
        if action == 'remove':
            subprocess.run(command + ['deletefile', target], check=True)
        else:
            with tempfile.TemporaryFile() as plaintext:
                subprocess.run(['rclone', '--config', original.name, 'cat', target], stdout=plaintext, check=True)
                size = plaintext.tell()
                plaintext.seek(0)
                subprocess.run(command + ['rcat', target, '--size', str(size)], stdin=plaintext, check=True)
           """, mode, selector, "repair" if repair else "remove")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--project", required=True)
    parser.add_argument("--origin", required=True)
    parser.add_argument("--reader-file", type=Path, required=True)
    parser.add_argument("--scratch-port", type=int)
    args = parser.parse_args()
    require(re.fullmatch(r"kufang2-m6-[a-z0-9_-]+-disposable", args.project), "only a disposable S1 fixture is permitted")
    source = Api(args.origin)
    block = source.port // 10 * 10
    scratch_port = args.scratch_port if args.scratch_port is not None else block + 2
    recovered = Api(f"http://127.0.0.1:{scratch_port}")
    require(recovered.port in range(block, block + 10) and source.port != recovered.port,
            "scratch port must differ from source and use the same port block")
    source_db, source_app, source_worker = (service(args.project, name) for name in ("db", "app", "worker"))
    require(not source_worker["State"]["Running"], "stop the ordinary worker for the physical drill")
    require(not docker("ps", "-q", "--filter", f"label=com.docker.compose.project={args.project}",
                       "--filter", "label=com.docker.compose.service=scheduler").stdout, "stop the scheduler for the drill")
    db = source_db["Id"]
    network = next(iter(source_db["NetworkSettings"]["Networks"]))
    scratch = f"kufang2-m6-s1-{secrets.token_hex(4)}"
    left, right, denied = Actor(), Actor(), Actor()
    west, east, item, member, allocation = (identity() for _ in range(5))
    seed(db, left, right, denied, (west, east), item, member)
    initial_png, high_png, low_png = (png(secrets.token_bytes(3)) for _ in range(3))
    first_key, high_key, low_key = (identity() for _ in range(3))
    first = receipt(item, 3, west, source.upload(left, initial_png))
    accepted = source.post(left, "/receipts", first_key, first)
    checkout_line = line(item, 1, west, "from") | {"loanAllocationIds": [allocation]}
    checkout = source.post(left, "/loans", identity(), {"memberId": member, "lines": [checkout_line]})
    job = query(db, "SELECT id FROM kufang.outbox WHERE topic='thumbnail' AND state='ready' ORDER BY id LIMIT 1;")
    worker(job, source_worker, network, args.project + "_media", scratch + "-worker")
    attachment = accepted["attachmentIds"][0]
    allowed = source.request(left, f"/attachments/{attachment}/thumbnail")
    require(allowed[0] == 200, "native thumbnail did not publish")
    thumbnail_hash = sha(allowed[2])
    export = source.post(left, "/exports", identity(), {"view": "movements", "query": {"placeId": west},
                        "format": "csv", "archive": {"includeAttachments": True}}, expected_status=202)
    export_id = export["id"]
    export_job = query(db, f"SELECT outbox_id FROM kufang.m4_export_job WHERE id='{export_id}';")
    worker(export_job, source_worker, network, args.project + "_media", scratch + "-worker")
    export_hashes = {}
    for part in ("download", "summary"):
        status, headers, data = source.request(left, f"/exports/{export_id}/{part}")
        require(status == 200 and (part == "summary" or headers["content-type"] == "application/zip"),
                "native archived export and summary did not publish")
        export_hashes[part] = sha(data)
    high = receipt(item, 2, east, source.upload(right, high_png))
    low = receipt(item, 4, west, source.upload(left, low_png))
    before = datetime.now(timezone.utc).isoformat()
    gate = 20943083
    gate_session = gate_process(db, gate)
    backup = [str(TOOLS / "backup"), "--project", args.project]
    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as tasks:
        pending = tasks.submit(source.post, left, "/receipts", low_key, low,
                               headers={"X-P3A-Gate-Before-Commit": str(gate)})
        try:
            wait_for(lambda: gate_waiting(db, gate), "low event did not allocate its ID before waiting")
            committed = lost_ack(db, source, right, high_key, high, gate + 1)
            query(db, "SELECT pg_create_restore_point('m6-wal-gap-a'); SELECT pg_switch_wal(); "
                      "SELECT pg_create_restore_point('m6-wal-gap-b'); SELECT pg_switch_wal();")
            boundary = tasks.submit(run, backup + ["checkpoint"])
            wait_for(lambda: b'restore point "kufang-' in docker("logs", "--since", before, db).stderr,
                     "checkpoint never wrote its restore marker")
        finally:
            open_gate(gate_session, gate)
        checkpoint_proof = json.loads(boundary.result().stdout)
        later = pending.result()
    checkpoint = checkpoint_proof["checkpoint"]
    require(int(later["eventId"]) < int(committed["eventId"]), "event allocation and commit order did not invert")
    source.post(left, "/settlements", identity(), {"lines": [{"loanAllocationId": allocation, "memberId": member,
                                                              "qty": "1", "lotId": None, "unitId": None,
                                                              "outcome": "returned", "to": west}]})
    incident = datetime.now(timezone.utc)
    started = time.monotonic()
    pins = []
    volumes = []
    try:
        restored = restore(args, scratch, checkpoint, promote=True)
        pins.append(restored["hold"])
        start_scratch(source_db, source_app, scratch, recovered)
        retained = {accepted["eventId"]: (west, 3), checkout["eventId"]: (west, -1), committed["eventId"]: (east, 2)}
        reconcile(scratch + "-db", retained, item, allocation, {west: 2, east: 2}, {"done": 1, "ready": 1})
        for rendition, digest in (("original", sha(initial_png)), ("thumbnail", thumbnail_hash)):
            private_read(recovered, left, denied, f"/attachments/{attachment}/{rendition}", attachment, digest)
        for part, digest in export_hashes.items():
            private_read(recovered, left, denied, f"/exports/{export_id}/{part}", export_id, digest)
        recovered.post(left, "/receipts", first_key, first, replay=True)
        reviewed = receipt(item, 4, west, recovered.upload(left, low_png))
        reissued = recovered.post(left, "/receipts", low_key, reviewed)
        recovered.post(left, "/receipts", low_key, reviewed, replay=True)
        reconcile(scratch + "-db", retained | {reissued["eventId"]: (west, 4)}, item, allocation,
                  {west: 6, east: 2}, {"done": 1, "ready": 2})
        rto = time.monotonic() - started
        rpo = (incident - datetime.fromisoformat(checkpoint["cutoffAt"])).total_seconds()
        print(f"Measured physical recovery RPO {rpo:.3f} s and RTO {rto:.3f} s", file=sys.stderr)
        thresholds_passed = 0 <= rpo <= 900 and rto <= 7200
        wal_start, wal_end = (int(checkpoint_proof["archive"][key], 16) for key in ("start", "end"))
        require(wal_end - wal_start >= 2, "fixture must have an interior segment to remove")
        gaps = {}
        for mode, selector in (("archive", f"{wal_start + 1:024X}"), ("media", sha(initial_png))):
            source_name = f"{scratch}-{mode}"
            clone = source_name + "-repo"
            volumes.append(clone)
            fault_clone(args.project, clone, source_db["Image"], args.reader_file, mode, selector)
            failed_started = time.monotonic()
            failed = restore(args, source_name, checkpoint, repo=clone, check=False)
            failed_seconds = time.monotonic() - failed_started
            pins.append(failed["hold"])
            require(failed["phase"] == mode, f"{mode} gap did not block service at its expected phase")
            cleanup(source_name)
            fault_clone(args.project, clone, source_db["Image"], args.reader_file, mode, selector, repair=True)
            repaired_started = time.monotonic()
            repaired = restore(args, source_name, checkpoint, repo=clone)
            gaps[mode] = {"failedPhase": failed["phase"], "failedSeconds": round(failed_seconds, 3),
                          "repairedSeconds": round(time.monotonic() - repaired_started, 3)}
            pins.append(repaired["hold"])
            cleanup(source_name)
        if thresholds_passed:
            run(backup + ["record-drill", restored["hold"]])
        print(json.dumps({"case": "decisive-release-transition-and-physical-restore", "physicalRecovery": "verified",
                          "rpoSeconds": round(rpo, 3), "rtoSeconds": round(rto, 3), "checkpoint": checkpoint,
                          "thresholdsPassed": thresholds_passed, "privateDownloadsVerified": 2 + len(export_hashes),
                          "retainedEvents": len(retained), "reissuedEvents": 1, "lostAcknowledgements": 1,
                          "gapControls": gaps}, sort_keys=True))
        if not thresholds_passed:
            print(f"CONTRACT ISSUE: measured RPO {rpo:.3f} s or RTO {rto:.3f} s missed M6 bounds", file=sys.stderr)
        return int(not thresholds_passed)
    finally:
        cleanup(scratch)
        for mode in ("archive", "media"):
            cleanup(f"{scratch}-{mode}")
        for volume in volumes:
            docker("volume", "rm", volume, check=False)
        for pin in pins:
            run(backup + ["release", pin], check=False)


if __name__ == "__main__":
    raise SystemExit(main())
