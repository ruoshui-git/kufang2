#!/usr/bin/env python3
"""Run the named M6 S2 load matrix on an authorized, quiet local slot."""
import argparse
from hashlib import sha256
import json
import platform
from pathlib import Path
import signal
import subprocess
from statistics import median
import sys
import tempfile
import time

sys.dont_write_bytecode = True

from fixture import ACTORS, HERE, HISTORY_CUTOFF, Fixture, actor, arena, core, instant, read_holdings, text
from http_client import Session, check
from measure import (Observer, THRESHOLDS, TIMED_SECONDS, WARM_SECONDS, percentile_failures,
                     thresholds, timed, verify_durable)
from stack import Deadline, ROOT, Stack, limits, revision, run, stop_signal
from workload import Workload, offers

PAIRED = "paired-capped-load"
BACKUP = "timed-peak-with-backup"
CHECKPOINT = "checkpoint-only-peak"


def arguments():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("case", choices=(PAIRED, BACKUP, CHECKPOINT))
    parser.add_argument("--revision", default="HEAD", help="committed M6 application revision")
    parser.add_argument("--output", type=Path, required=True, help="new local JSON report outside the checkout")
    parser.add_argument("--compose-overlay", type=Path)
    parser.add_argument("--prepare-backup-command")
    parser.add_argument("--backup-command")
    parser.add_argument("--scale", type=int, choices=(1, 10, 100), action="append",
                        help="focus a subsequent measurement on specific scales and record full matrix coverage")
    parser.add_argument("--peak-only", action="store_true", help="skip steady samples in the paired matrix")
    parser.add_argument("--slot", required=True, help="orchestrator-granted local measurement slot label")
    args = parser.parse_args()
    if args.case in (BACKUP, CHECKPOINT):
        if not all((args.compose_overlay, args.prepare_backup_command)):
            parser.error("backup and checkpoint cases require the S1 overlay and preparation command")
        if args.case == BACKUP and not args.backup_command:
            parser.error("the differential pair requires a timed backup command")
        if args.case == CHECKPOINT:
            if args.backup_command:
                parser.error("checkpoint-only mode runs its own checkpoint command")
            args.backup_command = "scripts/m6/recovery/backup --project {project} checkpoint"
        if args.scale not in (None, [10]) or args.peak_only:
            parser.error("the backup and checkpoint cases use the fixed 10× peak")
    if args.case == PAIRED and any((args.compose_overlay, args.prepare_backup_command, args.backup_command)):
        parser.error("choose a backup or checkpoint case for S1 overlap")
    if args.output.resolve().is_relative_to(ROOT):
        parser.error("put raw reports outside the checkout")
    return args


def prepare(stack, scale, args):
    stack.start_database()
    stack.start_app()
    fixture = Fixture(scale)
    fixture.seed(stack)
    data = fixture.verify_seed(stack)
    sessions = {login: Session(stack.origin, login, fixture.password, load_ingress=True) for login in ACTORS}
    work = Workload(fixture, sessions)
    work.setup_loans()
    work.controls()
    if args.prepare_backup_command:
        stack.command(args.prepare_backup_command, stdout=subprocess.DEVNULL, timeout=900)
    stack.start_jobs()
    return work, data


def size(stack):
    return stack.rows("""
        SELECT pg_database_size(current_database()) AS db_bytes,
               (SELECT count(*) FROM blob) AS blobs,
               (SELECT coalesce(sum(byte_length),0) FROM blob) AS db_media_bytes,
               (SELECT count(*) FROM event) AS events,
               (SELECT count(*) FROM stock_delta) AS stock_legs
    """)[0] | {"privateVolumeKiB": int(stack.compose("exec", "-T", "app", "du", "-sk",
                     "/var/lib/kufang/private", capture_output=True, text=True).stdout.split()[0])}


def plans(stack, work):
    seed = (HERE / "history.sql").read_text()
    original = read_holdings(stack)
    for cohort in range(work.fixture.scale):
        names = {"from": core(cohort, "shelf", 0), "to": core(cohort, "shelf", 1),
                 "item": core(cohort, "item", 4), "actor": actor("admin")}
        sql = seed
        for key, value in names.items():
            sql = sql.replace("{{" + key + "}}", text(value))
        stack.sql(sql, timeout=180)
    counters = stack.rows("""
        SELECT count(*) AS events, (SELECT count(*) FROM stock_delta d JOIN event e ON e.id=d.event_id
            WHERE e.note='S2 history growth') AS legs FROM event WHERE note='S2 history growth'
    """)[0]
    expected = work.fixture.scale * 20_000
    if counters != {"events": expected, "legs": expected * 2} or read_holdings(stack) != original:
        raise AssertionError("History-growth pairs changed holdings or omitted events/legs")
    stack.sql("ANALYZE;")
    return {"historyGrowth": counters, "plans": capture_plans(stack, work)}


def capture_plans(stack, work):
    area = core(0, "area", 0)
    page = check(work.sessions["admin"].request(
        "GET", "/holdings", query={"placeId": area, "q": "synthetic cohort", "condition": "fit", "limit": 1}), 200).data()
    # Execute the app's actual Laravel query builder in the runtime role and captured ACL.
    source = (HERE / "explain.php").read_bytes()
    now = instant()
    return json.loads(stack.compose(
        "exec", "-T", "app", "sh", "-ec",
        'umask 077; f=$(mktemp); trap \'rm -f "$f"\' EXIT; cat > "$f"; php "$f" "$@"',
        "s2", actor("admin"), core(0, "shelf", 0), area, work.initial_loan_checkout,
        HISTORY_CUTOFF, now, core(0, "lot", 0), page["nextCursor"], core(0, "item", 0),
        input=source, capture_output=True, timeout=180).stdout)


def revocation_control(stack, work):
    # Establish authorized status and byte access before revoking a frozen scope.
    stack.compose("stop", "--timeout", "5", "worker")
    owner = work.sessions["west"]
    hidden = arena("room", 8)

    def enqueue(key):
        result = check(owner.request("POST", "/reports", {"filters": {"placeId": hidden}},
                                     key=arena("revocation", key)), 202).data()
        report_id = result["id"]
        row = stack.rows(f"SELECT id FROM outbox WHERE topic='holdings_csv' AND report_id={text(report_id)}")[0]
        return report_id, row["id"]

    def run_job(job):
        # An explicit job ID enables the production-test hooks. Default to the
        # real clock here because these jobs were enqueued by live-clock requests.
        stack.compose("run", "--rm", "--no-deps", "-T", "-e", "P3B_WORKER_CLOCK=real", "worker",
                      "php", "artisan", "kufang:worker-once", str(job), timeout=30)

    ready_id, ready_job = enqueue("ready")
    run_job(ready_job)
    ready = check(owner.request("GET", f"/reports/{ready_id}"), 200).data()
    if ready["status"] != "ready" or ready["attachmentId"] is None:
        raise AssertionError("Authorized control report was not published")
    attachment = f"/attachments/{ready['attachmentId']}/original"
    artifact = check(owner.request("GET", attachment), 200)
    if sha256(artifact.body).hexdigest() != ready["manifest"]["digest"]:
        raise AssertionError("Authorized control report digest differs from its manifest")

    rid, job = enqueue("queued")
    stack.sql(f"""BEGIN;
        INSERT INTO capability(account_id,name,place_id,mode)
        VALUES ({text(actor('west'))},'report',{text(hidden)},'deny');
        UPDATE account SET auth_rev=auth_rev+1 WHERE id={text(actor('west'))};
        COMMIT;
    """)
    run_job(job)
    actual = stack.rows(f"""
      SELECT r.state,(r.result_digest IS NULL) AS no_digest,
             (SELECT count(*) FROM attachment WHERE report_id=r.id) AS attachments,
             o.state AS job_state,o.tries,o.error_code,e.outbox_id IS NULL AS no_effect
      FROM report r JOIN outbox o ON o.report_id=r.id LEFT JOIN outbox_effect e ON e.outbox_id=o.id
      WHERE r.id={text(rid)}
    """)
    if actual != [{"state": "failed", "no_digest": True, "attachments": 0, "job_state": "failed",
                   "tries": 1, "error_code": "FORBIDDEN", "no_effect": True}]:
        raise AssertionError(f"Revoked report did not fail with no publication: {actual}")
    check(owner.request("GET", f"/reports/{rid}"), 404, "NOT_FOUND")
    check(owner.request("GET", f"/reports/{ready_id}"), 404, "NOT_FOUND")
    check(owner.request("GET", attachment), 404, "NOT_FOUND")

    # Regrant restores access to the original bytes and exposes only the failed status of the queued report.
    stack.sql(f"""BEGIN;
        DELETE FROM capability WHERE account_id={text(actor('west'))}
          AND name='report' AND place_id={text(hidden)} AND mode='deny';
        UPDATE account SET auth_rev=auth_rev+1 WHERE id={text(actor('west'))};
        COMMIT;
    """)
    failed = check(owner.request("GET", f"/reports/{rid}"), 200).data()
    if failed["status"] != "failed" or failed["attachmentId"] is not None or failed["manifest"] is not None:
        raise AssertionError("Report after regrant disclosed a failed publication")
    if check(owner.request("GET", attachment), 200).body != artifact.body:
        raise AssertionError("Regranted report bytes changed")
    return "revoked frozen report scope blocked publication and download"


def single(stack, image, args, spec):
    scale, rate, memory, repeat, overlap, capture = spec
    sample = {"scale": scale, "rate": rate, "memoryMiB": memory, "repetition": repeat,
              "backupExpected": overlap, "queryPlansExpected": capture}
    started = time.monotonic()
    try:
        with Deadline(7200 if scale == 100 else None):
            stack.envelope = limits(memory, stack.backup, load_ingress=stack.load_ingress)
            stack.configure(image, args.compose_overlay)
            if stack.backup:
                stack.docker_resources = True
                stack.compose("up", "-d", "--no-build", "backup-repository")
            warm_rate = rate
            warm = offers(warm_rate, WARM_SECONDS, False)
            work, _ = prepare(stack, scale, args)
            sample["warmup"] = timed(stack, work, warm, WARM_SECONDS)
            sample["warmup"].pop("outcomes")
            if sample["warmup"]["unplannedErrors"] or not sample["warmup"]["queueDrained"]:
                sample["warmup"]["failure"] = "Warmup contained unplanned outcomes or exceeded drain"
            stack.down()
            if stack.backup:
                stack.docker_resources = True
                stack.compose("up", "-d", "--no-build", "backup-repository")
            schedule = offers(rate, TIMED_SECONDS, rate == 12, steady_samples=rate == 4 and scale <= 10)
            sample["manifest"] = [{"index": o.index, "atSeconds": o.offset, "operation": o.operation,
                                   "actor": o.login, "main": o.main} for o in schedule]
            work, seed = prepare(stack, scale, args)
            sample["seed"] = seed
            sample["startingSizes"] = size(stack)
            observer = Observer(stack)
            sample |= timed(stack, work, schedule, TIMED_SECONDS, args.backup_command if overlap else None,
                            observer, backup_type=None if args.case == CHECKPOINT else "diff")
            sample["observations"] = observer.summary()
            sample["endingSizes"] = size(stack)
            sample["controls"] = work.cases
            sample["controlHttpOutcomes"] = dict(work.control_counts)
            sample["commandLedger"] = work.expected_commands()
            sample["plannedHttpRequests"] = sum(2 if o.operation in ("count", "image") else 1 for o in schedule)
            verification_errors = []
            try:
                sample["reconciliation"], events = work.reconcile(stack)
                sample["durable"], sample["workerEffects"] = verify_durable(stack, work, events, sample)
            except (AssertionError, KeyError, ValueError, subprocess.SubprocessError) as error:
                verification_errors.append(str(error))
            if rate == 12:
                try:
                    sample["controls"].append(revocation_control(stack, work))
                except (AssertionError, KeyError, ValueError, subprocess.SubprocessError) as error:
                    verification_errors.append(str(error))
            sample["verificationFailures"] = verification_errors
            if "failure" in sample["warmup"]:
                verification_errors.append(sample["warmup"]["failure"])
            if capture:
                sample["queryPlans"] = plans(stack, work)
            sample["failures"] = thresholds(
                sample, memory == 3072, performance=scale <= 10 and args.case != BACKUP,
                per_run_percentiles=args.case != PAIRED or (scale, rate) != (10, 12),
            )
    except (AssertionError, KeyError, OSError, ValueError, RuntimeError, subprocess.SubprocessError) as error:
        sample.setdefault("failures", []).append(str(error))
    finally:
        # Signalled deadlines must also stop and remove both application and backup resources.
        stack.down()
        sample["wallSeconds"] = time.monotonic() - started
    return sample


def specs(args):
    if args.case == BACKUP:
        return [(10, 12, 3072, 1, False, False), (10, 12, 3072, 1, True, False)]
    if args.case == CHECKPOINT:
        return [(10, 12, 3072, 1, True, False)]
    return [(scale, rate, 3072, repeat, False, scale == 10 and rate == 12 and repeat == 1)
            for scale in args.scale or (1, 10, 100) for rate in ((12,) if args.peak_only else (4, 12))
            for repeat in range(1, 4 if scale == 10 and rate == 12 else 2)] + (
            [(100, 12, 1536, 1, False, False)] if not args.scale or 100 in args.scale else [])


def peak_medians(samples):
    peaks = [s for s in samples if (s["scale"], s["rate"]) == (10, 12)]
    if not peaks:
        return None
    if len(peaks) != 3 or any(not THRESHOLDS.keys() <= s.get("budgetClasses", {}).keys() for s in peaks):
        return {"failures": ["M6-01 three complete 10× peak latency distributions are required"]}
    classes = {kind: {p: median(s["budgetClasses"][kind][p] for s in peaks) for p in ("p95", "p99")}
               for kind in THRESHOLDS}
    return {"budgetClasses": classes, "failures": percentile_failures(classes)}


def compare_pair(base, backup):
    result = {"p95DeltaSeconds": {}, "throughputDeltaPerSecond": None, "checkpointWriteDeltas": []}
    if "completedPerSecondInWindow" not in base or "completedPerSecondInWindow" not in backup:
        return result
    result["throughputDeltaPerSecond"] = backup["completedPerSecondInWindow"] - base["completedPerSecondInWindow"]
    for kind, values in backup["latencyByOperation"].items():
        if kind in base["latencyByOperation"]:
            result["p95DeltaSeconds"][kind] = values["p95"] - base["latencyByOperation"][kind]["p95"]
    by_index = {r["offer"]["index"]: r["result"]["requests"] for r in base["outcomes"]}
    for write in backup.get("backup", {}).get("writesOverlappingCheckpoint", []):
        requests = [r for r in by_index.get(write["offerIndex"], []) if r["method"] == "POST"]
        if requests:
            result["checkpointWriteDeltas"].append(write | {
                "noBackupRequestSeconds": sum(r["end"] - r["start"] for r in requests),
            })
    return result


def write_report(stream, report):
    stream.seek(0)
    json.dump(report, stream, indent=2)
    stream.write("\n")
    stream.truncate()
    stream.flush()


def main():
    args = arguments()
    signal.signal(signal.SIGTERM, stop_signal)
    args.output = args.output.resolve()
    current = revision(args.revision)
    if args.compose_overlay and not args.compose_overlay.is_file():
        raise SystemExit("S1 Compose overlay does not exist")
    available = specs(args)
    generator = {name: sha256((HERE / name).read_bytes()).hexdigest()
                 for name in ("core.sql", "history.sql", "fixture.py", "workload.py",
                              "http_client.py", "stack.py", "ingress.compose.yml", "ingress.conf")}
    report = {"case": args.case, "m6Revision": current, "harnessRevision": revision("HEAD"),
              "slot": args.slot, "rngSeed": 101,
              "generatorSha256": generator, "profile": "production-test", "pythonVersion": platform.python_version(), "offerWindowSeconds": TIMED_SECONDS,
              "warmupSeconds": WARM_SECONDS, "runsExpected": len(available), "runs": []}
    with args.output.open("x") as output, tempfile.TemporaryDirectory(prefix="kufang2-m6-s2-") as temp:
        total_started = time.monotonic()
        stack = Stack(temp, "load", memory=3072, backup=args.case in (BACKUP, CHECKPOINT), load_ingress=True)
        try:
            image = stack.build(current, "production-test")
            report["appBuildWallSeconds"] = time.monotonic() - total_started
            report["imageId"] = stack.docker("image", "inspect", "--format", "{{.Id}}", image,
                                            capture_output=True, text=True).stdout.strip()
            if stack.backup:
                stack.env["KUFANG_BACKUP_BUILD"] = current
                stack.configure(image, args.compose_overlay)
                stack.compose("build", "db", "backup-repository", timeout=1800)
                run([str(ROOT / "scripts/m6/recovery/backup"), "provision", "--file",
                     stack.env["KUFANG_BACKUP_WRITER_FILE"], "--image", stack.project + "-db:backup"],
                    cwd=ROOT, env=stack.env)
            for spec in available:
                sample = single(stack, image, args, spec)
                report["runs"].append(sample)
                print(f"{args.case} {spec[0]}x {spec[1]}/s {spec[2]} MiB #{spec[3]}: "
                      f"{'FAIL' if sample['failures'] else 'PASS'} ({sample['wallSeconds']:.1f}s)", flush=True)
                write_report(output, report)
            if args.case == PAIRED and (medians := peak_medians(report["runs"])) is not None:
                report["10xPeakMedian"] = medians
            if args.case == BACKUP:
                report["matchedDifference"] = compare_pair(*report["runs"])
        finally:
            try:
                stack.close()
            finally:
                report["wallSeconds"] = time.monotonic() - total_started
                write_report(output, report)
    return int(any(sample["failures"] for sample in report["runs"])
               or bool(report.get("10xPeakMedian", {}).get("failures")))


if __name__ == "__main__":
    raise SystemExit(main())
