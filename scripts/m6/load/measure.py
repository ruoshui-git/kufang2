"""Measured schedules, backup overlap validation, and service/DB observations."""
from collections import Counter, defaultdict
from concurrent.futures import ThreadPoolExecutor, wait
from datetime import datetime
import csv
from dataclasses import asdict
from decimal import Decimal
from hashlib import sha256
import io
import json
from math import ceil
from pathlib import Path
import subprocess
import threading
import time

from fixture import text
from http_client import check
from stack import CPUSET
from workload import BUDGET_CLASS, row_key

THRESHOLDS = {"current": (1, 2), "historical": (2, 4), "ordinary": (2, 4),
              "upload": (3, 6), "csv_enqueue": (3, 6)}
WARM_SECONDS, TIMED_SECONDS, DRAIN_SECONDS = 60, 180, 120
SAMPLE_INTERVAL = 1
STATS_SETTLE_SECONDS = 11


def until(deadline):
    remaining = deadline - time.monotonic()
    if remaining > 0:
        time.sleep(remaining)


def percentiles(seconds):
    series = sorted(seconds)
    return {"n": len(series), **{f"p{p}": series[ceil(len(series) * p / 100) - 1] if series else None
                                 for p in (50, 95, 99)}, "max": series[-1] if series else None}


def epoch(value):
    instant = datetime.fromisoformat(value.replace("Z", "+00:00"))
    if instant.utcoffset() is None:
        raise ValueError("S1 timestamp is missing a UTC offset")
    return instant.timestamp()


def validate_backup(proof, returncode, started, completed, peak_start, peak_end, *, backup_type="diff"):
    if returncode or proof.get("state") != "verified":
        raise ValueError("S1 backup did not verify")
    backup, wal, media, checkpoint = (proof[key] for key in ("backup", "archive", "media", "checkpoint"))
    if backup["type"] != backup_type:
        raise ValueError("Unexpected S1 backup type for timed overlap")
    if backup_type is None:
        if backup["status"] != "skipped" or any(backup[k] is not None for k in ("label", "startedAt", "finishedAt")):
            raise ValueError("Checkpoint-only run included a physical backup")
    elif backup["status"] != "verified" or not backup["label"]:
        raise ValueError("S1 backup lacks a completed differential identity")
    elif not started <= epoch(backup["startedAt"]) < epoch(backup["finishedAt"]) <= completed:
        raise ValueError("S1 differential ran outside the measured command")
    if wal["status"] != "verified" or media["status"] != "verified":
        raise ValueError("S1 WAL or media proof is incomplete")
    cp_start, cp_end = epoch(checkpoint["startedAt"]), epoch(checkpoint["finishedAt"])
    cutoff = epoch(checkpoint["cutoffAt"])
    wal_at, media_at = epoch(wal["verifiedAt"]), epoch(media["verifiedAt"])
    if not (peak_start + 4.95 <= started <= completed <= peak_end
            and started <= cp_start <= cutoff <= cp_end <= completed and cutoff <= min(wal_at, media_at)
            and max(wal_at, media_at) <= completed + .05
            and checkpoint["lsn"]):
        raise ValueError("S1 proof does not establish a real backup/checkpoint wholly inside the timed peak")
    held = checkpoint["barrierHeldMs"]
    if checkpoint["method"] == "writer-barrier":
        if not 0 <= held <= 2000 or held > (cp_end - cp_start) * 1000 + 2:
            raise ValueError("Writer barrier exceeds the 2 s bound or its recorded checkpoint interval")
    elif checkpoint["method"] != "equivalent-capture" or held != 0:
        raise ValueError("Unknown or unbounded S1 checkpoint method")
    return proof


def backup_run(stack, command, start, wall, result, backup_type):
    until(start + 5)
    started = time.time()
    try:
        subprocess_result = stack.command(command, check=False, capture_output=True, text=True,
                                          timeout=max(1, start + TIMED_SECONDS - time.monotonic()))
        finished = time.time()
        result.update(started=started, finished=finished, returncode=subprocess_result.returncode)
        if subprocess_result.stderr.strip():
            result["diagnostic"] = subprocess_result.stderr.strip()[-4096:]
        proof = json.loads(subprocess_result.stdout)
        result["proof"] = proof
        validate_backup(proof, subprocess_result.returncode, started, finished, wall, wall + TIMED_SECONDS, backup_type=backup_type)
    except (KeyError, TypeError, ValueError, subprocess.TimeoutExpired, OSError) as error:
        result["failure"] = str(error)
    finally:
        result.setdefault("finished", time.time())


class Observer:
    """Read cgroups from the host and sample database wait/queue state from one control session."""
    def __init__(self, stack):
        self.stack = stack
        self.stop = threading.Event()
        self.samples = []
        self.errors = []
        self.containers = {name: stack.container(name) for name in stack.envelope}
        if not all(self.containers.values()):
            raise RuntimeError("All measured services, including any S1 repository, must be running")
        self.cgroups = {}
        self.actual_caps = {}
        self.states = {}
        for name, cid in self.containers.items():
            item = json.loads(stack.docker("inspect", cid, capture_output=True).stdout)[0]
            host, state = item["HostConfig"], item["State"]
            memory, cpu = stack.envelope[name]
            nanos = host["NanoCpus"] or int(1e9 * host["CpuQuota"] / (host["CpuPeriod"] or 100000))
            if (host["Memory"], host["MemorySwap"], nanos) != (memory * 1024**2, memory * 1024**2, int(cpu * 1e9)):
                raise RuntimeError(f"Missing or wrong measured limit for {name}")
            if host.get("CpusetCpus") != CPUSET:
                raise RuntimeError(f"Missing shared 2 vCPU cpuset for {name}")
            self.actual_caps[name] = {"bytes": host["Memory"], "memoryPlusSwapBytes": host["MemorySwap"],
                                      "nanoCpus": nanos, "cpuset": host["CpusetCpus"],
                                      "cpuShares": host.get("CpuShares")}
            self.states[name] = (state["StartedAt"], item["RestartCount"])
            try:
                cgroup = next(line.split(":", 2)[2] for line in
                              Path(f"/proc/{state['Pid']}/cgroup").read_text().splitlines()
                              if line.startswith("0::"))
                path = Path("/sys/fs/cgroup") / cgroup.lstrip("/")
                if cgroup == "/" or not (path / "memory.peak").is_file():
                    raise ValueError("host PID does not expose the container cgroup")
                self.cgroups[name] = path
            except (OSError, StopIteration, ValueError) as error:
                self.errors.append(f"{name}: {error}")
        self.thread = threading.Thread(target=self.observe, daemon=True)
        self.expected_samples = 0
        self.alive_at_stop = False

    def start_sampling(self):
        self.started = time.monotonic()
        self.thread.start()

    def stop_sampling(self):
        if self.stop.is_set():
            return
        self.expected_samples = ceil((time.monotonic() - self.started) / SAMPLE_INTERVAL)
        self.alive_at_stop = self.thread.is_alive()
        self.stop.set()
        self.thread.join(timeout=8)
        if self.thread.is_alive():
            self.errors.append("observer did not stop after its sampling deadline")

    @staticmethod
    def number(path):
        return int(path.read_text().strip())

    @staticmethod
    def metrics(path):
        return {key: int(value) for key, value in (line.split() for line in path.read_text().splitlines())}

    @staticmethod
    def rss(path):
        rss = []
        for pid in (path / "cgroup.procs").read_text().split():
            try:
                values = Path(f"/proc/{pid}/status").read_text().splitlines()
            except (FileNotFoundError, ProcessLookupError):
                # A task can exit after cgroup.procs is read. Procfs may
                # report ENOENT on open or ESRCH while reading status.
                continue
            rss.extend(int(line.split()[1]) * 1024 for line in values if line.startswith("VmRSS:"))
        return sum(rss)

    def observe(self):
        while not self.stop.is_set():
            started = time.monotonic()
            try:
                queue = self.stack.rows("""
                  SELECT count(*) FILTER (WHERE state='ready' AND run_after<=now()) AS ready,
                      count(*) FILTER (WHERE state='leased') AS leased,
                      count(*) FILTER (WHERE state='failed') AS failed,
                      count(*) FILTER (WHERE state='leased' AND lease_until<=now()) AS expired,
                      coalesce(max(extract(epoch FROM now()-run_after))
                          FILTER (WHERE state='ready' AND run_after<=now()), 0) AS oldest_ready_s,
                      (SELECT count(*) FROM pg_stat_activity WHERE datname=current_database()) AS connections,
                      (SELECT count(*) FROM pg_stat_activity WHERE datname=current_database()
                          AND usename IN ('kufang_runtime','kufang_worker_runtime','kufang_draft_worker',
                                          'kufang_migration','kufang_operator','kufang_backup')) AS application_connections,
                      (SELECT count(*) FROM pg_stat_activity WHERE wait_event_type='Lock'
                          AND datname=current_database()) AS lock_waiters,
                      (SELECT count(*) FROM pg_locks WHERE NOT granted) AS locks_not_granted,
                      (SELECT deadlocks FROM pg_stat_database WHERE datname=current_database()) AS deadlocks
                  FROM outbox
                """, timeout=6)[0]
                resources = {}
                for name, group in self.cgroups.items():
                    memory = self.metrics(group / "memory.stat")
                    resources[name] = {"current": self.number(group / "memory.current"),
                                       "peak": self.number(group / "memory.peak"),
                                       "anon": memory["anon"], "summedRss": self.rss(group),
                                       "swap": self.number(group / "memory.swap.current"),
                                       "cpu": self.metrics(group / "cpu.stat"),
                                       "memoryEvents": self.metrics(group / "memory.events")}
                self.samples.append({"at": started, "db": queue, "resources": resources})
            except Exception as error:
                self.errors.append(f"observer: {type(error).__name__}: {error}")
            self.stop.wait(max(0, SAMPLE_INTERVAL - (time.monotonic() - started)))

    def summary(self):
        resource = {}
        for name, cid in self.containers.items():
            observed = [s["resources"][name] for s in self.samples if name in s["resources"]]
            item = json.loads(self.stack.docker("inspect", cid, capture_output=True).stdout)[0]
            state = item["State"]
            cpu_delta = {}
            if len(observed) > 1:
                first, last = observed[0]["cpu"], observed[-1]["cpu"]
                cpu_delta = {key: last[key] - first[key]
                             for key in ("nr_periods", "nr_throttled", "throttled_usec")
                             if key in first and key in last}
            events = [sample["memoryEvents"] for sample in observed]
            try:
                events.append(self.metrics(self.cgroups[name] / "memory.events"))
            except (OSError, KeyError, ValueError) as error:
                self.errors.append(f"{name}: final memory.events: {type(error).__name__}: {error}")
            resource[name] = {
                "oomKilled": state["OOMKilled"], "running": state["Running"],
                "restarted": self.states[name] != (state["StartedAt"], item["RestartCount"]),
                "oomEvents": max((event["oom"] for event in events), default=None),
                "oomKills": max((event["oom_kill"] for event in events), default=None),
                "swapPeakBytes": max((r["swap"] for r in observed), default=None),
                "cgroupPeakBytes": max((r["peak"] for r in observed), default=None),
                "sampledAnonPeakBytes": max((r["anon"] for r in observed), default=None),
                "sampledSummedRssPeakBytes": max((r["summedRss"] for r in observed), default=None),
                "cpuSeconds": ((observed[-1]["cpu"]["usage_usec"] - observed[0]["cpu"]["usage_usec"]) / 1e6
                               if len(observed) > 1 else None),
                "cpuPeriods": cpu_delta.get("nr_periods"),
                "cpuThrottledPeriods": cpu_delta.get("nr_throttled"),
                "cpuThrottledSeconds": (cpu_delta["throttled_usec"] / 1e6
                                        if "throttled_usec" in cpu_delta else None),
            }
        maxima = {k: max((sample["db"][k] for sample in self.samples), default=None)
                  for k in ("ready", "leased", "failed", "expired", "oldest_ready_s", "connections",
                            "application_connections", "lock_waiters", "locks_not_granted", "deadlocks")}
        combined_peak = max((sum(c["current"] for c in s["resources"].values()) for s in self.samples), default=None)
        return {"actualCaps": self.actual_caps, "services": resource, "dbMax": maxima,
                "sampledAggregateMemoryPeakBytes": combined_peak, "samples": len(self.samples),
                "errors": self.errors, "expectedSamples": self.expected_samples,
                "aliveAtStop": self.alive_at_stop}


def run_counters(stack):
    return stack.rows("""
        SELECT (SELECT count(*) FROM outbox WHERE state='failed') AS failed,
               deadlocks FROM pg_stat_database WHERE datname=current_database()
    """, timeout=5)[0]


def timed(stack, work, plan, seconds, backup=None, observer=None, *, backup_type="diff"):
    baseline = run_counters(stack) if observer else None
    start = time.monotonic() + .25
    wall = time.time() + (start - time.monotonic())
    finish = start + seconds
    backup_result = {}
    backup_thread = None
    if backup:
        backup_thread = threading.Thread(target=backup_run, daemon=True,
                                         args=(stack, backup, start, wall, backup_result, backup_type))
        backup_thread.start()
    if observer:
        observer.start_sampling()
    pool = ThreadPoolExecutor(max_workers=48)
    futures = {}
    try:
        for offer in plan:
            until(start + offer.offset)
            futures[offer] = pool.submit(work.run, offer, start, time.monotonic())
        until(finish)
        timed_end = run_counters(stack) if observer else None
        _, pending = wait(futures.values(), timeout=max(0, finish + DRAIN_SECONDS - time.monotonic()))
        if pending:
            for future in pending:
                future.cancel()
        # Continue sampling until the worker queue reaches terminal state or the same drain deadline.
        settled = False
        drained_failures = None
        if not pending:
            while time.monotonic() < finish + DRAIN_SECONDS:
                queue = stack.rows("""
                    SELECT count(*) FILTER (WHERE state IN ('ready','leased')) AS pending,
                           count(*) FILTER (WHERE state='failed') AS failed
                    FROM outbox
                """, timeout=5)[0]
                drained_failures = queue["failed"]
                if queue["pending"] == 0:
                    settled = True
                    break
                time.sleep(.25)
        snapshot = time.monotonic()
        outcomes = {offer: future.result() for offer, future in futures.items()
                    if future.done() and not future.cancelled()}
        if backup_thread:
            backup_thread.join(timeout=1)
        # Backends publish pending statistics within about ten seconds of going
        # idle; read the final counter after that, outside the measured drain.
        # Observer coverage and resource summaries end at the drain snapshot.
        if observer:
            observer.stop_sampling()
            time.sleep(STATS_SETTLE_SECONDS)
        drained = run_counters(stack) if observer else None
        report = summarize(outcomes, plan, start, finish, snapshot, settled)
        report["clock"] = {"monotonicStart": start, "utcEpochStart": wall}
        if observer:
            report["counterDeltas"] = {
                "failedOutbox": max(timed_end["failed"], drained_failures or 0,
                                    *(s["db"]["failed"] for s in observer.samples)) - baseline["failed"],
                "timedDeadlocks": timed_end["deadlocks"] - baseline["deadlocks"],
                "runDeadlocks": max(timed_end["deadlocks"], drained["deadlocks"]) - baseline["deadlocks"],
            }
        if backup:
            add_overlap(report, backup_result, outcomes, wall, start, seconds)
        report["outcomes"] = [{"offer": asdict(offer), "result": asdict(result)}
                              for offer, result in outcomes.items()]
        return report
    finally:
        pool.shutdown(wait=False, cancel_futures=True)
        if observer:
            observer.stop_sampling()


def summarize(outcomes, plan, started, finish, snapshot, settled):
    offered = Counter(offer.operation for offer in plan)
    operation_time = defaultdict(list)
    service_time = defaultdict(list)
    queue_time = defaultdict(list)
    budgets = defaultdict(list)
    codes = Counter()
    errors = Counter()
    statuses = Counter()
    upload_retries = 0
    observed = [o for o in outcomes.values() if o.completed is not None]
    for result in outcomes.values():
        if result.queue_seconds is not None:
            queue_time[result.operation].append(result.queue_seconds)
        upload_retries += max(0, len(result.upload_attempts) - 1)
        # Record physical upload statuses, including recovered 503s.
        for req in result.upload_attempts + [r for r in result.requests if r["route"] != "uploads"]:
            if "status" not in req:
                continue
            statuses[str(req["status"])] += 1
            if req["code"]:
                codes[req["code"]] += 1
        if result.error:
            errors[result.error] += 1
        if result.operation == "image":
            for request in result.requests:
                if request["status"] != 201:
                    continue
                name = "upload" if request["route"] == "uploads" else "evidence"
                elapsed = request["end"] - request["offer"]
                operation_time[name].append(elapsed)
                service_time[name].append(request["end"] - request["start"])
                budgets[BUDGET_CLASS[name]].append(elapsed)
        if result.completed is None:
            continue
        duration = result.completed - result.offered
        operation_time[result.operation].append(duration)
        service_time[result.operation].append(result.request_seconds)
        if result.operation != "image":
            budgets[BUDGET_CLASS[result.operation]].append(duration)
    num_main = sum(offer.main for offer in plan)
    completed_in_window = sum(offer.main and r.completed is not None and r.completed <= finish
                              for offer, r in outcomes.items())
    return {
        "offered": dict(offered), "completed": dict(Counter(r.operation for r in observed)),
        "logicalOffers": num_main, "logicalCompletedInWindow": completed_in_window,
        "completedFractionInWindow": completed_in_window / num_main,
        "offeredPerSecond": num_main / (finish - started),
        "completedPerSecondInWindow": completed_in_window / (finish - started),
        "drainSeconds": max(0, snapshot - finish), "queueDrained": settled,
        "unfinishedOffers": len(plan) - len(outcomes), "unplannedErrors": dict(errors),
        "httpStatusCounts": dict(statuses), "machineErrors": dict(codes), "uploadRetries": upload_retries,
        "latencyByOperation": {k: percentiles(series) for k, series in operation_time.items()},
        "requestTimeByOperation": {k: percentiles(series) for k, series in service_time.items()},
        "queueTimeByOperation": {k: percentiles(series) for k, series in queue_time.items()},
        "budgetClasses": {k: percentiles(series) for k, series in budgets.items()},
    }


def add_overlap(report, result, outcomes, wall, start, seconds):
    if not result:
        result["failure"] = "S1 command supplied no peak result"
    related = []
    overlap = 0
    if "started" in result and "finished" in result:
        overlap = max(0, min(wall + seconds, result["finished"]) - max(wall, result["started"]))
    if "failure" not in result:
        checkpoint = result["proof"]["checkpoint"]
        if checkpoint["method"] == "writer-barrier" and checkpoint["barrierHeldMs"] > 0:
            barrier_start = epoch(checkpoint["startedAt"]) - wall + start
            barrier_end = epoch(checkpoint["finishedAt"]) - wall + start
            related = [{"offerIndex": o.index, "operation": o.operation,
                        "requestSeconds": req["end"] - req["start"]}
                       for o, r in outcomes.items() for req in r.requests
                       if req["method"] == "POST" and req["start"] < barrier_end and req["end"] > barrier_start]
    report["backup"] = result | {"overlapSeconds": overlap, "writesOverlappingCheckpoint": related}


def thresholds(report, primary, *, performance, per_run_percentiles):
    failures = list(report.get("verificationFailures", []))
    if report["unplannedErrors"] or report["unfinishedOffers"]:
        failures.append("unplanned HTTP outcomes or offers left unfinished")
    if not report["queueDrained"]:
        failures.append("drain deadline left queued or leased work")
    counters = report["counterDeltas"]
    if counters["failedOutbox"] > 0:
        failures.append("failed outbox jobs increased during the run")
    if "runDeadlocks" not in counters:
        failures.append("post-drain deadlock measurement is missing")
    elif max(counters["timedDeadlocks"], counters["runDeadlocks"]) > 0:
        failures.append("PostgreSQL deadlocks increased during the timed window or drain")
    observations = report["observations"]
    db = observations["dbMax"]
    if (db["application_connections"] or 0) > 32 or (db["connections"] or 0) > 36:
        failures.append("database connection use exceeded the primary allowance")
    if (not observations["aliveAtStop"] or not observations["samples"] or observations["errors"]
            or observations["samples"] < .9 * observations["expectedSamples"]):
        failures.append("resource/DB measurements are incomplete")
    if "failure" in report.get("backup", {}):
        failures.append("backup did not complete with verified WAL/media within the peak")
    if primary and any(s["oomKilled"] or s["oomEvents"] or s["oomKills"] or s["restarted"] or not s["running"]
                       for s in report["observations"]["services"].values()):
        failures.append("primary service OOM, loss or restart")
    if performance and report["completedFractionInWindow"] < .95:
        failures.append("M6-01 completed fewer than 95% of main offers in the timed window")
    if performance and report["drainSeconds"] > DRAIN_SECONDS:
        failures.append("M6-01 drain exceeded 120 s")
    if performance:
        classes = report["budgetClasses"]
        missing = THRESHOLDS.keys() - classes.keys()
        if report["offered"].get("bulk") and "bulk" not in classes:
            missing.add("bulk")
        if missing:
            failures.append("M6-01 missing latency samples for " + ", ".join(sorted(missing)))
        if per_run_percentiles:
            failures.extend(percentile_failures(classes))
        if classes.get("bulk", {}).get("max", 0) > 20:
            failures.append("M6-01 a 1,000-line post exceeded 20 s")
        for kind, stats in report.get("durable", {}).items():
            if stats["max"] is not None and stats["max"] > 120:
                failures.append(f"M6-01 {kind} durable completion exceeded 120 s")
    return failures


def percentile_failures(classes):
    return [f"M6-01 {kind} p95/p99 exceeded {p95}/{p99} s"
            for kind, (p95, p99) in THRESHOLDS.items() if kind in classes
            and (classes[kind]["p95"] > p95 or classes[kind]["p99"] > p99)]


def verify_durable(stack, work, events, report):
    expected = {("notification_fanout", f"event:{event}") for event in events}
    expected |= {("thumbnail", digest + ":thumbnail") for digest in work.image_intents}
    expected |= {("holdings_csv", report_id) for report_id in work.report_intents}
    rows = stack.rows("""
      SELECT o.topic,o.effect_key,o.payload,o.state,o.tries,e.completed_at,
             o.error_code,(e.outbox_id IS NOT NULL) AS durable,
             e.outcome
      FROM outbox o LEFT JOIN outbox_effect e ON e.outbox_id=o.id
    """)
    if any(r["state"] not in ("done", "failed") or (r["state"] == "done" and not r["durable"]) for r in rows):
        raise AssertionError("outbox contains undrained work or a completed job without a durable effect")
    indexed = {(r["topic"], r["effect_key"]): r for r in rows
               if r["topic"] in ("thumbnail", "holdings_csv", "notification_fanout")}
    if expected != set(indexed) or any(r["state"] != "done" for r in indexed.values()):
        raise AssertionError("outbox intent/effect set or terminal outcome differs from independent manifest")
    wall, mono = report["clock"]["utcEpochStart"], report["clock"]["monotonicStart"]
    durable = {"csv": [], "image": []}
    for report_id, (login, acknowledged) in work.report_intents.items():
        session = work.sessions[login]
        recipient = work.sessions["viewer"]
        data = check(session.request("GET", f"/reports/{report_id}"), 200).data()
        if data["status"] != "ready":
            raise AssertionError("CSV status differs from terminal job")
        attachment = "/attachments/" + data["attachmentId"] + "/original"
        artifact = check(session.request("GET", attachment), 200)
        check(recipient.request("GET", f"/reports/{report_id}"), 404, "NOT_FOUND")
        check(recipient.request("GET", attachment), 404, "NOT_FOUND")
        if sha256(artifact.body).hexdigest() != data["manifest"]["digest"]:
            raise AssertionError("published CSV digest mismatch")
        expected_rows = {key: qty for key, qty in work.fixture.holdings.items() if qty > 0}
        # Both selected CSV accounts have read and report across both temples.
        actual = {}
        for row in csv.DictReader(io.StringIO(artifact.body.decode("utf-8"))):
            key = row_key({k: v or None for k, v in row.items()})
            if key in actual:
                raise AssertionError("CSV repeated a holding key")
            actual[key] = Decimal(row["qty"])
        if actual != expected_rows or int(data["manifest"]["rowCount"]) != len(expected_rows):
            raise AssertionError("CSV rows differ from independent authorized historical ledger")
        job = indexed["holdings_csv", report_id]
        started = next(r["start"] for offer in report["outcomes"] if offer["offer"]["operation"] == "csv"
                       for r in offer["result"]["requests"] if r["end"] == acknowledged)
        durable["csv"].append(epoch(job["completed_at"]) - wall + mono - started)
    for digest, (login, attachment, acknowledged) in work.image_intents.items():
        session = work.sessions[login]
        route = "/attachments/" + attachment
        original = check(session.request("GET", route + "/original"), 200)
        thumbnail = check(session.request("GET", route + "/thumbnail"), 200)
        if login != "west":
            check(work.sessions["viewer"].request("GET", route + "/original"), 404, "NOT_FOUND")
            check(work.sessions["viewer"].request("GET", route + "/thumbnail"), 404, "NOT_FOUND")
        else:
            check(work.sessions["viewer"].request("GET", route + "/original"), 200)
            check(work.sessions["viewer"].request("GET", route + "/thumbnail"), 200)
        job = indexed["thumbnail", digest + ":thumbnail"]
        derivative = stack.rows("SELECT digest FROM derivative WHERE original_digest=" + text(digest) +
                                " AND profile='thumbnail'")
        if (sha256(original.body).hexdigest() != digest or sha256(thumbnail.body).hexdigest() != job["outcome"]["digest"]
                or derivative != [{"digest": job["outcome"]["digest"]}]):
            raise AssertionError("evidence bytes or one-derivative identity mismatch")
        started = next(r["start"] for offer in report["outcomes"] if offer["offer"]["operation"] == "image"
                       for r in offer["result"]["requests"] if r["end"] == acknowledged)
        durable["image"].append(epoch(job["completed_at"]) - wall + mono - started)
    if any(value < -.05 for values in durable.values() for value in values):
        raise AssertionError("durable completion clock precedes its enqueue request")
    return {kind: percentiles([max(0, n) for n in series]) for kind, series in durable.items()}, {
        "checkedIntents": len(rows), "attemptsByTopic": dict(Counter(r["topic"] for r in rows for _ in range(r["tries"])))
    }
