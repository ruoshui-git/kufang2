#!/usr/bin/env python3
"""Run the S2 half of decisive-release-transition-and-physical-restore."""
import argparse
from concurrent.futures import ThreadPoolExecutor
from contextlib import contextmanager
from datetime import datetime, timedelta, timezone
from hashlib import sha256
from http.client import HTTPException
import json
from pathlib import Path
import re
import select
import signal
import subprocess
import sys
import tarfile
import tempfile
import time

sys.dont_write_bytecode = True
HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parent / "load"))
from fixture import Fixture, actor, arena, instant, png, read_holdings, text
from http_client import Session, check
from stack import ROOT, Stack, revision, run, stop_signal
from workload import line

V1 = "29e16b6"
CASE = "decisive-release-transition-and-physical-restore"
STOCK_KIND = "receipt"
ROOM = arena("room", 3)
ITEM = arena("item", 0)


def assert_that(condition, problem):
    if not condition:
        raise AssertionError(problem)


def poll(work, seconds, problem):
    deadline = time.monotonic() + seconds
    while time.monotonic() < deadline:
        value = work()
        if value:
            return value
        time.sleep(.1)
    raise AssertionError(problem)


class Gate:
    def __init__(self, stack, number):
        self.stack, self.number = stack, number
        self.process = None

    def __enter__(self):
        self.process = subprocess.Popen(
            self.stack.compose_argv("exec", "-T", "db", "sh", "-ec",
                'export PGPASSWORD="$POSTGRES_PASSWORD"; exec psql -XqtA -P pager=off -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"'),
            env=self.stack.env, stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)
        self.process.stdin.write(f"SELECT pg_advisory_lock(1345536257,{self.number});\n")
        self.process.stdin.flush()
        if not select.select([self.process.stdout], [], [], 5)[0] or self.process.stdout.readline() != "\n":
            self.release()
            raise RuntimeError("Could not acquire test advisory gate")
        return self

    def waiting(self):
        def read():
            return self.stack.sql("SELECT pid FROM pg_locks WHERE locktype='advisory' "
                                  f"AND classid=1345536257 AND objid={self.number} AND NOT granted;",
                                  output=True)
        return int(poll(read, 8, f"Worker never arrived at gate {self.number}"))

    def release(self):
        if self.process is not None:
            self.process.stdin.close()
            try:
                self.process.wait(timeout=5)
            except subprocess.TimeoutExpired:
                self.process.kill()
                self.process.wait()
                raise
            finally:
                self.process.stdout.close()
                self.process = None

    def __exit__(self, *_):
        self.release()


def shift(time_value, seconds):
    time_at = datetime.fromisoformat(time_value.replace("Z", "+00:00"))
    return (time_at + timedelta(seconds=seconds)).astimezone(timezone.utc).strftime("%Y-%m-%dT%H:%M:%S.%fZ")


def open_upload(session, number):
    payload = png(number, 512 * 1024)
    digest = sha256(payload).hexdigest()
    data = check(session.request("POST", "/uploads", payload, key=arena("release-upload", number),
                 headers={"Content-Type": "image/png", "X-Content-Sha256": digest}), 201).data()
    assert_that(data["digest"] == digest and data["bytes"] == len(payload), "Upload acknowledgement mismatch")
    contents = {"lines": [line(ITEM, to=ROOM)],
                "evidence": [{"uploadId": data["uploadId"], "filename": "synthetic.png", "required": True}]}
    return digest, contents, arena("release-post", number)


def post_receipt(session, body, key, *, replay=False):
    response = check(session.request("POST", "/receipts", body, key=key), 201)
    assert_that((response.headers.get("idempotency-replayed") == "true") == replay,
                "Unexpected receipt replay disposition")
    return response.data()


def committed(stack, key):
    return stack.rows("SELECT response->'data' AS data FROM request_receipt WHERE command='POST /receipts' "
                      f"AND actor_id={text(actor('admin'))} AND request_key={text(key)}")


def media_canary(stack, session, viewer, attachment, digest, *, derivative=None):
    original = f"/attachments/{attachment}/original"
    thumb = f"/attachments/{attachment}/thumbnail"
    original_bytes = check(session.request("GET", original), 200)
    assert_that(sha256(original_bytes.body).hexdigest() == digest and
                "no-store" in original_bytes.headers["cache-control"], "Original digest or private cache mismatch")
    check(viewer.request("GET", original), 404, "NOT_FOUND")
    check(viewer.request("GET", thumb), 404, "NOT_FOUND")
    if derivative:
        image = check(session.request("GET", thumb), 200)
        assert_that(sha256(image.body).hexdigest() == derivative, "Published derivative bytes differ")
    else:
        check(session.request("GET", thumb), 409, "FILE_PENDING")


def http_fault(stack, session, viewer, number, phase):
    digest, body, key = open_upload(session, number)
    expected_commit = phase == "After-Commit"
    with Gate(stack, number) as gate, ThreadPoolExecutor(max_workers=1) as executor:
        future = executor.submit(session.request, "POST", "/receipts", body, key=key,
                                 headers={f"X-P3A-Gate-{phase}": str(number)})
        try:
            backend = gate.waiting()
            stored = stack.app_php("echo hash_file('sha256', '/var/lib/kufang/private/'.$argv[1]);",
                                   digest).decode()
            assert_that(stored == digest, "Original was not durable at the HTTP acknowledgement gate")
            prior = committed(stack, key)
            assert_that(bool(prior) == expected_commit, "Independent commit record disagrees with fault checkpoint")
        finally:
            stack.compose("kill", "-s", "SIGKILL", "app")
        try:
            future.result(timeout=15)
        except (HTTPException, OSError):
            pass
        else:
            raise AssertionError("HTTP client saw a response after handler was killed at the gate")
        # The blocked advisory-lock query needs to return before PostgreSQL can
        # observe that the killed PHP process closed its connection.
        gate.release()
        poll(lambda: stack.sql(f"SELECT NOT EXISTS (SELECT FROM pg_stat_activity WHERE pid={backend});",
                               output=True) == "t", 5, "Killed HTTP handler's transaction remained open")
    stack.start_app()
    data = post_receipt(session, body, key, replay=expected_commit)
    assert_that(not prior or prior == [{"data": data}], "Committed response changed after the retry")
    assert_that(post_receipt(session, body, key, replay=True) == data, "Second replay changed the receipt")
    assert_that(committed(stack, key) == [{"data": data}], "Retry wrote a duplicate receipt")
    media_canary(stack, session, viewer, data["attachmentIds"][0], digest)
    return data["eventId"], {"phase": phase, "commitBeforeRetry": expected_commit,
                             "firstRetryReplayed": expected_commit, "secondRetryReplayed": True}


def job_state(stack, job):
    rows = stack.rows(f"""
      SELECT o.id,o.topic,o.state,o.schema_version,o.payload,o.tries,o.lease_token,
          o.lease_until,o.error_code,(e.outbox_id IS NOT NULL) AS durable,e.outcome
      FROM outbox o LEFT JOIN outbox_effect e ON e.outbox_id=o.id WHERE o.id={int(job)}
    """)
    assert_that(len(rows) == 1, "Missing or duplicate job identity")
    return rows[0]


def new_job(stack, session, number, posts):
    digest, body, key = open_upload(session, number)
    posted = post_receipt(session, body, key)
    posts.append(posted["eventId"])
    jobs = stack.rows(f"SELECT id FROM outbox WHERE topic='thumbnail' AND event_id={int(posted['eventId'])}")
    assert_that(len(jobs) == 1 and len(posted["attachmentIds"]) == 1, "Posting lacks one native V1/V2 intent")
    artifact = stack.app_php(r"""
       require 'vendor/autoload.php'; use App\Domain\Media\Media;
       echo hash('sha256', Media::thumbnail(Media::read($argv[1]),'image/png'));
    """, digest).decode()
    return jobs[0]["id"], digest, posted["attachmentIds"][0], artifact


def worker_args(stack, job, clock, gate=None, mutation=None, fault=None):
    args = ["run", "--rm", "--no-deps", "-T", "-e", "P3B_WORKER_CLOCK=" + clock, "-e",
            "P3B_WORKER_LEASE_SECONDS=60"]
    if gate:
        args += ["-e", f"P3B_WORKER_GATE_BEFORE_PUBLISH={gate}"]
    if mutation:
        args += ["-v", f"{mutation}:/app/app/Domain/Jobs/Worker.php:ro"]
    if fault:
        args += ["-v", f"{HERE / 'pg_fault.py'}:/tmp/s2_pg_fault.py:ro",
                 "worker", "python3", "/tmp/s2_pg_fault.py", fault, str(job)]
    else:
        args += ["worker", "php", "artisan", "kufang:worker-once", str(job)]
    return stack.compose_argv(*args)


def work(stack, job, clock, *, fault=None):
    result = run(worker_args(stack, job, clock, fault=fault), env=stack.env,
                 capture_output=True, text=True, timeout=25)
    if fault:
        return json.loads(result.stdout.splitlines()[-1])
    return None


@contextmanager
def worker_at_gate(stack, job, clock, number, mutation=None):
    with Gate(stack, number) as gate:
        with tempfile.TemporaryFile() as log:
            process = subprocess.Popen(worker_args(stack, job, clock, number, mutation),
                                       env=stack.env, stdout=log, stderr=log)
            try:
                gate.waiting()
                yield gate, process
            finally:
                gate.release()
                try:
                    status = process.wait(timeout=10)
                except subprocess.TimeoutExpired:
                    process.kill()
                    process.wait()
                    raise
                if status != 0:
                    log.seek(0)
                    detail = log.read().decode(errors="replace").strip()
                    raise AssertionError(f"Worker exited {status} at publication gate\n{detail}")


def publication(stack, job, expected, want_state, tries):
    lease = job_state(stack, job)
    actual = stack.rows(f"SELECT profile,digest FROM derivative WHERE original_digest={text(expected[1])}")
    if want_state == "leased":
        assert_that(lease["state"] == "leased" and not lease["durable"] and actual == [],
                    "stale publisher changed the leased job or published derivative metadata")
    else:
        assert_that(lease["state"] == "done" and lease["durable"] and lease["outcome"]["digest"] == expected[3]
                    and actual == [{"profile": "thumbnail", "digest": expected[3]}],
                    "current worker did not publish exactly one artifact and one effect")
    assert_that(lease["tries"] == tries, "Unexpected job redelivery count")
    return lease


def readiness(stack, expected, service="candidate"):
    php = r"""
        $response = @get_headers('http://127.0.0.1:8320/ready')[0] ?? '';
        if (preg_match('/ (\d{3}) /',$response,$m)) { echo $m[1]; }
    """
    def fetch():
        result = stack.app_php(php, service=service)
        return int(result) if result else None
    observed = poll(fetch, 10, "Readiness route did not answer")
    assert_that(observed == expected, f"Readiness expected {expected}, received {observed}")
    return observed


def matched_v1_set(stack, directory):
    capture_started = time.monotonic()
    db = directory / "v1.dump"
    media = directory / "v1-media.tar"
    rows = stack.rows("SELECT digest,byte_length FROM blob ORDER BY digest")
    with db.open("wb") as stream:
        stack.compose("exec", "-T", "db", "sh", "-ec", 'export PGPASSWORD="$POSTGRES_PASSWORD"; '
                      'exec pg_dump -Fc -U "$POSTGRES_USER" -d "$POSTGRES_DB"', stdout=stream)
    with db.open("rb") as stream:
        inventory = stack.compose("exec", "-T", "db", "pg_restore", "-l", capture_output=True, stdin=stream).stdout
    assert_that(b" TABLE kufang request_receipt " in inventory and b" TABLE kufang outbox " in inventory,
                "Logical recovery set lacks required DB tables")
    # The app is stopped. A tools container mounts exactly the retained private volume.
    with media.open("wb") as stream:
        stack.compose("run", "--rm", "--no-deps", "-T", "worker", "tar", "-C",
                      "/var/lib/kufang/private", "-cf", "-", ".", stdout=stream)
    with tarfile.open(media) as archive:
        for row in rows:
            content = archive.extractfile("./" + row["digest"])
            assert_that(content is not None, "Matched recovery set missing referenced original")
            with content:
                actual = content.read()
                assert_that(len(actual) == row["byte_length"] and sha256(actual).hexdigest() == row["digest"],
                            "Matched recovery set contains incorrect media bytes")
    return {"logicalDatabaseSha256": sha256(db.read_bytes()).hexdigest(),
            "privateMediaTarSha256": sha256(media.read_bytes()).hexdigest(), "verifiedBlobCount": len(rows),
            "databaseBytes": db.stat().st_size, "mediaTarBytes": media.stat().st_size,
            "capturedAt": instant(), "wallSeconds": time.monotonic() - capture_started}


def fence_mutation(ref, temp):
    command = ["git", "show", f"{ref}:kufang/app/Domain/Jobs/Worker.php"]
    original = run(command, cwd=ROOT, capture_output=True, text=True).stdout
    mutated, count = re.subn(r"(    public static function fence\([^\n]+\): bool\n    \{\n).*?(\n    \})",
                             r"\1        return true;\2", original, flags=re.S)
    assert_that(count == 1, "Could not locate the real fence for the test-only mutation")
    path = temp / "Worker.mutated.php"
    path.write_text(mutated)
    # The containing directory stays private. The read-only bind mount must be
    # readable by the container worker even when the caller uses umask 077.
    path.chmod(0o644)
    return path


def mutation_control(stack, session, viewer, ref, posts, temp):
    scenario = new_job(stack, session, 704004, posts)
    job = scenario[0]
    modified = fence_mutation(ref, temp)
    with worker_at_gate(stack, job, instant(), 704005, modified) as (gate, stale):
        lease = publication(stack, job, scenario, "leased", 1)
        with worker_at_gate(stack, job, shift(lease["lease_until"], 1), 704006) as (new_gate, new_worker):
            reclaimed = publication(stack, job, scenario, "leased", 2)
            assert_that(lease["lease_token"] != reclaimed["lease_token"], "Mutation control did not replace the token")
            gate.release()
            assert_that(stale.wait(timeout=5) == 0, "Mutated worker did not reach guarded publication")
            try:
                publication(stack, job, scenario, "leased", 2)
            except AssertionError as failure:
                assert_that("stale publisher" in str(failure), "Fence mutation failed for an unrelated reason")
            else:
                raise AssertionError("Removing the fence did not falsify the stale-publication assertion")
            new_gate.release()
            assert_that(new_worker.wait(timeout=5) == 0, "Replacement worker failed after media mutation")
    state = publication(stack, job, scenario, "done", 2)
    media_canary(stack, session, viewer, scenario[2], scenario[1], derivative=state["outcome"]["digest"])
    return "stale-publication assertion failed when the lease fence was disabled in the worker fixture"


def reconcile(stack, fixture, posted_events):
    expected = {int(i) for i in posted_events}
    rows = stack.rows(f"""
        SELECT e.id,e.kind,ep.place_id,h.item_id,d.qty::text,l.line_no,
              (SELECT count(*) FROM audit a WHERE a.event_id=e.id AND a.action='post') AS audits,
              (SELECT count(*) FROM attachment a WHERE a.event_id=e.id AND a.required) AS attached
        FROM event e JOIN event_place ep ON e.id=ep.event_id
        JOIN stock_delta d ON e.id=d.event_id JOIN holding h ON h.id=d.holding_id
        JOIN event_line l ON l.event_id=e.id WHERE e.id>{fixture.initial_event}
    """)
    receipt_events = [int(r["event_id"]) for r in stack.rows(
        "SELECT response->'data'->>'eventId' AS event_id FROM request_receipt WHERE command='POST /receipts'")]
    assert_that(len(rows) == len(expected) and {r["id"] for r in rows} == expected
                and len(receipt_events) == len(expected) and set(receipt_events) == expected,
                "Release lost, duplicated or introduced unplanned receipt effects")
    for row in rows:
        assert_that((row["kind"], row["place_id"], row["item_id"], row["qty"], row["line_no"],
                     row["audits"], row["attached"]) == (STOCK_KIND, ROOM, ITEM, "1", 1, 1, 1),
                    "Release receipt ledger/audit/evidence did not reconcile")
    holdings = fixture.holdings.copy()
    holdings[(ROOM, ITEM, None, None, "fit")] += len(expected)
    assert_that(read_holdings(stack) == holdings, "Release final full-key holding mismatch")
    count = stack.rows(f"SELECT count(*) AS events FROM event WHERE id>{fixture.initial_event}")[0]["events"]
    assert_that(count == len(expected), "Unexpected unpaired release event")
    return {"receipts": len(rows), "signedLegs": len(rows), "holdingKeys": len(holdings)}


def migration_names(stack):
    return [row["migration"] for row in stack.rows("SELECT migration FROM public.migrations ORDER BY id")]


def unsupported_control(stack):
    stack.sql(f"""
        INSERT INTO outbox (topic,schema_version,effect_key,actor_id,payload,state,run_after)
        VALUES ('thumbnail',99,'s2-unsupported',{text(actor('admin'))},'{{}}','ready',now()-interval '1 second');
    """)
    job = stack.rows("SELECT id FROM outbox WHERE effect_key='s2-unsupported'")[0]["id"]
    before = job_state(stack, job)
    work(stack, job, instant())
    assert_that(job_state(stack, job) == before and before["state"] == "ready" and before["tries"] == 0,
                "V1 consumed an unsupported payload")
    return job


def settle_auxiliary_work(stack, session, viewer, allowed_unsupported, posts):
    jobs = stack.rows("""
        SELECT o.id,o.topic,o.state,o.payload,a.id AS attachment
        FROM outbox o LEFT JOIN attachment a ON a.event_id=o.event_id AND a.required
        WHERE o.effect_key <> 's2-unsupported' AND o.state<>'done' ORDER BY o.id
    """)
    for job in jobs:
        work(stack, job["id"], instant())
        completed = job_state(stack, job["id"])
        assert_that(completed["state"] == "done" and completed["durable"], "Release left an unexpected incomplete intent")
        if job["topic"] == "thumbnail":
            media_canary(stack, session, viewer, job["attachment"], job["payload"]["originalDigest"],
                         derivative=completed["outcome"]["digest"])
    inventory = stack.rows("""
       SELECT o.id,o.topic,o.state,o.schema_version,o.event_id,o.effect_key,e.outbox_id IS NOT NULL AS has_effect
       FROM outbox o LEFT JOIN outbox_effect e ON o.id=e.outbox_id ORDER BY o.id
    """)
    assert_that(all((r["state"], r["has_effect"]) == ("done", True) for r in inventory
                    if r["id"] != allowed_unsupported), "Incomplete or duplicate durable worker outcome")
    ids = {int(event) for event in posts}
    actual = [r for r in inventory if r["id"] != allowed_unsupported]
    assert_that(len(actual) == len(ids) * 2
                and {r["event_id"] for r in actual if r["topic"] == "thumbnail"} == ids
                and {r["effect_key"] for r in actual if r["topic"] == "notification_fanout"} ==
                {f"event:{event}" for event in ids}, "Release intent inventory differs from the independent post manifest")
    unsupported, = [r for r in inventory if r["id"] == allowed_unsupported]
    assert_that(unsupported["state"] == "ready" and unsupported["schema_version"] == 99
                and not unsupported["has_effect"], "Unsupported intent was modified")
    return {"jobIntents": len(inventory), "durableEffects": len(inventory) - 1,
            "unsupportedRetained": 1}


def transition(stack, v1, v2, v2_ref, report, temp):
    stack.configure(v1)
    stack.start_database()
    stack.start_app()
    fixture = Fixture(0)
    fixture.seed(stack)
    report["fixture"] = fixture.verify_seed(stack)
    admin, viewer = (Session(stack.origin, login, fixture.password) for login in ("admin", "viewer"))
    posts = []
    report["httpAcknowledgementLoss"] = []
    for index, phase in enumerate(("Before-Commit", "After-Commit")):
        posted, result = http_fault(stack, admin, viewer, 703010 + index, phase)
        posts.append(posted)
        report["httpAcknowledgementLoss"].append(result)

    unsupported = unsupported_control(stack)
    report["v1Migrations"] = migration_names(stack)
    crash = new_job(stack, admin, 703020, posts)
    report["workerBeforeEffect"] = work(stack, crash[0], instant(), fault="before-effect")
    lease = publication(stack, crash[0], crash, "leased", 1)
    derivative_on_disk = stack.app_php("echo hash_file('sha256','/var/lib/kufang/private/'.$argv[1]);",
                                      crash[3]).decode()
    assert_that(derivative_on_disk == crash[3], "Worker died before derivative durability")
    media_canary(stack, admin, viewer, crash[2], crash[1])
    assert_that(lease["schema_version"] == 1 and lease["topic"] == "thumbnail",
                "Expected unmodified native V1 thumbnail payload")
    stale = new_job(stack, admin, 703030, posts)
    stack.compose("stop", "--timeout", "5", "app")
    report["preUpgradeLogicalSet"] = matched_v1_set(stack, temp)
    assert_that(job_state(stack, crash[0]) == lease, "Matched-set capture altered the retained V1 lease")

    # Boot V2 on the old schema through an internal-only candidate, then migrate.
    stack.configure(v2)
    stack.compose("up", "-d", "--no-build", "candidate")
    report["readinessBeforeMigration"] = readiness(stack, 503)
    assert_that(not stack.container("app"), "A public listener was routed during failed readiness")
    stack.compose("stop", "--timeout", "5", "candidate")
    stack.configure(v1)
    with worker_at_gate(stack, stale[0], instant(), 703031) as (old_gate, old_process):
        old_lease = publication(stack, stale[0], stale, "leased", 1)
        stack.configure(v2)
        stack.migrate()
        migrations = migration_names(stack)
        assert_that(set(report["v1Migrations"]) < set(migrations), "V2 added no real applied migration")
        report["v2Migrations"] = migrations
        report["addedMigrations"] = sorted(set(migrations) - set(report["v1Migrations"]))
        stack.compose("up", "-d", "--no-build", "candidate")
        report["readinessAfterMigration"] = readiness(stack, 200)
        stack.compose("stop", "--timeout", "5", "candidate")
        stack.start_app()
        assert_that(job_state(stack, crash[0]) == lease and job_state(stack, stale[0]) == old_lease,
                    "Activation changed a pre-existing V1 lease")
        # Advance only the harness clock. A current token is held by real V2 code
        # before the V1 contender is released into the real publication fence.
        with worker_at_gate(stack, stale[0], shift(old_lease["lease_until"], 1), 703032) as (new_gate, new_process):
            new_lease = publication(stack, stale[0], stale, "leased", 2)
            assert_that(new_lease["lease_token"] != old_lease["lease_token"] and
                        new_lease["payload"] == old_lease["payload"], "V2 did not preserve the payload under a new lease")
            old_gate.release()
            assert_that(old_process.wait(timeout=5) == 0, "V1 publisher did not re-enter the publication path")
            assert_that(publication(stack, stale[0], stale, "leased", 2) == new_lease,
                        "Stale publisher modified the re-acquired lease")
            new_gate.release()
            assert_that(new_process.wait(timeout=5) == 0, "V2 publisher did not complete")
    done = publication(stack, stale[0], stale, "done", 2)
    media_canary(stack, admin, viewer, stale[2], stale[1], derivative=done["outcome"]["digest"])
    # A V2 claim issued strictly before expiry leaves the original V1 lease untouched.
    work(stack, crash[0], shift(lease["lease_until"], -1))
    assert_that(job_state(stack, crash[0]) == lease, "V2 took an unexpired V1 lease")
    work(stack, crash[0], shift(lease["lease_until"], 1))
    publication(stack, crash[0], crash, "done", 2)
    media_canary(stack, admin, viewer, crash[2], crash[1], derivative=crash[3])
    report["retainedLease"] = {"schemaVersion": lease["schema_version"], "topic": lease["topic"],
                               "publishedAttempts": 2, "stalePublisherBlocked": True,
                               "prematureClaimBlocked": True, "payloadPreserved": True}

    after = new_job(stack, admin, 703040, posts)
    report["workerCommitAcknowledgementLoss"] = work(stack, after[0], instant(), fault="after-commit")
    outcome = publication(stack, after[0], after, "done", 1)
    work(stack, after[0], instant())
    assert_that(publication(stack, after[0], after, "done", 1) == outcome,
                "Restart re-published after a committed but unacknowledged job")
    media_canary(stack, admin, viewer, after[2], after[1], derivative=after[3])
    report["fenceMutation"] = mutation_control(stack, admin, viewer, v2_ref, posts, temp)
    report["effects"] = settle_auxiliary_work(stack, admin, viewer, unsupported, posts)

    # Runnable forward repair: replace the app container from the exact V2 build
    # over the same migrated DB and private volume and verify the recorded effect.
    stack.compose("stop", "--timeout", "5", "app")
    stack.compose("rm", "-f", "app")
    stack.start_app()
    report["forwardRepairReadiness"] = readiness(stack, 200, "app")
    work(stack, after[0], instant())
    assert_that(publication(stack, after[0], after, "done", 1) == outcome, "Forward recovery repeated a terminal effect")
    media_canary(stack, admin, viewer, after[2], after[1], derivative=after[3])
    report["reconciliation"] = reconcile(stack, fixture, posts)


def worker_oom(stack, image, report):
    stack.configure(image)
    stack.start_database()
    stack.start_app()
    fixture = Fixture(0)
    fixture.seed(stack)
    report["fixture"] = fixture.verify_seed(stack)
    admin, viewer = (Session(stack.origin, login, fixture.password) for login in ("admin", "viewer"))
    posts = []
    job = new_job(stack, admin, 704010, posts)
    job_id = job[0]
    report["fault"] = work(stack, job_id, instant(), fault="oom-before-effect")
    assert_that(report["fault"]["oomKills"] == 1, "Missing kernel OOM evidence")
    original = publication(stack, job_id, job, "leased", 1)
    work(stack, job_id, instant())
    assert_that(job_state(stack, job_id) == original, "Worker reclaimed a live lease")
    poll(lambda: stack.sql(f"SELECT clock_timestamp() >= lease_until FROM outbox WHERE id={int(job_id)};",
                           output=True) == "t", 65, "Killed worker's lease never expired")
    with worker_at_gate(stack, job_id, instant(), 704011):
        reclaimed = publication(stack, job_id, job, "leased", 2)
        assert_that(reclaimed["lease_token"] != original["lease_token"] and
                    reclaimed["payload"] == original["payload"], "Expired job was not re-claimed intact")
    published = publication(stack, job_id, job, "done", 2)
    work(stack, job_id, instant())
    assert_that(publication(stack, job_id, job, "done", 2) == published, "Finished job replay changed its effect")
    media_canary(stack, admin, viewer, job[2], job[1], derivative=job[3])
    report["job"] = {"leaseExpired": True, "replacementToken": True, "tries": published["tries"],
                     "durableEffects": 1, "publishedDerivatives": 1}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--revision", default="HEAD", help="committed M6 V2 application revision")
    parser.add_argument("--slot", required=True, help="orchestrator-granted local drill slot label")
    parser.add_argument("--output", required=True, type=Path, help="new local JSON report outside the checkout")
    parser.add_argument("--worker-oom-only", action="store_true", help="prove a capped worker OOM and lease recovery")
    args = parser.parse_args()
    output = args.output.resolve()
    if output.is_relative_to(ROOT):
        parser.error("put raw reports outside the checkout")
    v1_ref, v2_ref = revision(V1), revision(args.revision)
    if v1_ref == v2_ref and not args.worker_oom_only:
        parser.error("V2 must be a different committed M6 build")
    signal.signal(signal.SIGTERM, stop_signal)
    part = "worker-oom" if args.worker_oom_only else "release-transition"
    report = {"case": CASE, "part": part, "slot": args.slot, "v2Revision": v2_ref, "result": "failed"}
    if not args.worker_oom_only:
        report["v1Revision"] = v1_ref
    started = time.monotonic()
    with output.open("x") as stream, tempfile.TemporaryDirectory(prefix="kufang2-m6-s2-release-") as temp:
        stack = Stack(temp, "release")
        try:
            v2 = stack.build(v2_ref, "production-test")
            if args.worker_oom_only:
                worker_oom(stack, v2, report)
            else:
                v1 = stack.build(v1_ref, "production-test")
                v1_ship = stack.build(v1_ref, "production")
                v2_ship = stack.build(v2_ref, "production")
                report["images"] = {}
                for name, tag in (("v1", v1), ("v2", v2), ("v1Production", v1_ship), ("v2Production", v2_ship)):
                    report["images"][name] = stack.docker("image", "inspect", "--format", "{{.Id}}", tag,
                                                          capture_output=True, text=True).stdout.strip()
                assert_that(report["images"]["v1Production"] != report["images"]["v2Production"],
                            "V1 and V2 production image identities are identical")
                production = stack.docker("run", "--rm", "--name", stack.project + "-refusal", "--network", "none",
                                          "--memory=128m", "--memory-swap=128m", "--cpus=.25",
                                          "-e", "KUFANG_P3A_TEST_HOOKS=1", v2_ship, "php", "-v",
                                          check=False, capture_output=True, text=True)
                assert_that(production.returncode == 2 and "production refuses" in production.stderr,
                            "Production image accepted production-test hooks")
                report["productionHookRefusal"] = True
                transition(stack, v1, v2, v2_ref, report, Path(temp))
            report["result"] = "passed"
        except (AssertionError, OSError, KeyError, ValueError, subprocess.SubprocessError) as error:
            report["failure"] = str(error)
        finally:
            try:
                stack.close()
            finally:
                report["wallSeconds"] = time.monotonic() - started
                json.dump(report, stream, indent=2)
                stream.write("\n")
    print(f"{CASE} {part}: {report['result']} ({report['wallSeconds']:.1f}s)")
    return int(report["result"] != "passed")


if __name__ == "__main__":
    raise SystemExit(main())
