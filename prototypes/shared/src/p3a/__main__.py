"""Entry points for the common P3a gate and deterministic volume fixtures."""

import argparse
import hashlib
import http.client
import json
import os
import sys
import time
from pathlib import Path

import psycopg

from . import counts, domain, generated, goldens, schedules, wire_cases
from . import p3b_auth, p3b_delivery, p3b_production, p3b_workflows
from .db import Reader, connect
from .oracle import Violation, require
from .p3b_support import Adapter
from .runner import ADV, INV, Case, CaseReport, Client, Report, tagged
from .seeds import manifest
from .setup import prepare
from .wire import ROOT


def ids(adv, *invariants):
    return (f"ADV-{adv:02}", *tagged(*invariants))


CASES = (
    ("frozen-digests", tagged(6, 8, 15), goldens.offline),
    ("wire-goldens", ids(15, 6, 8, 9, 11, 15, 21), goldens.runtime),
    ("transport-and-bindings", tagged(6, 10, 12, 15), wire_cases.requests),
    ("site-instant-floor", tagged(6, 8, 10, 11, 15), wire_cases.site_instant_floor),
    ("nul-and-same-place-wire", tagged(4, 5, 6, 12, 15), wire_cases.nul_and_same_place),
    ("receipt-identity", ids(1, 4, 6, 15, 20), schedules.replay),
    ("interrupted-ledger-effect", ids(2, 4, 6, 18, 20), schedules.lost_response_and_fault),
    ("retry-exhaustion-and-terminated-writer", ids(2, 4, 6, 20), schedules.retry_and_terminated_connection),
    ("split-lot-concurrent-issue", ids(3, 1, 2, 14, 20), schedules.gross_race),
    ("retirement-and-rollback", ids(4, 4, 5, 20, 22), schedules.retirement_race),
    ("opposite-transfer", ids(5, 1, 4, 6, 20), schedules.opposite),
    ("count-with-movement", ids(6, 8, 10, 11, 20), schedules.count_race),
    ("count-boundary-and-provenance", ids(7, 7, 8, 10, 11), counts.boundary),
    ("count-correction-immutability", ids(7, 7, 8, 9, 15), counts.count_correction_immutability),
    ("loan-only-inverse-authorization", (*ids(8, 7, 13, 15), "ADV-18"), domain.loan_only_inverse_authorization),
    ("reversal-dependencies", ids(8, 2, 6, 7, 13), domain.reversals),
    ("multi-borrower-and-damage", ids(9, 4, 7, 13, 14), domain.damage_and_loans),
    ("borrower-and-donor-eligibility", ids(9, 13, 15), domain.party_eligibility),
    ("serial-checkout-race", ids(10, 3, 4, 13, 20), schedules.serial_race),
    ("serial-count-identity", ids(11, 3, 8, 9, 22), counts.serial_count),
    ("confirm-count-custody-conflict", ids(11, 3, 8, 9), counts.confirm_custody_conflict),
    ("expiry-and-fefo", ids(12, 10, 14), domain.expiry),
    ("catalog-lot-and-serial-wire", tagged(10, 14, 15, 22), domain.catalog_resources),
    ("conversion-and-aliases", ids(13, 7, 12, 15, 22), domain.conversion_and_catalog),
    ("unconfigured-entry-unit", ids(13, 6, 12), domain.unconfigured_entry_unit),
    ("retired-item-line-precedence", ids(13, 4, 6, 12, 22), domain.retired_line_precedence),
    ("atomic-thousand-line-receipt", ids(14, 4, 5, 6, 20), schedules.batch),
    ("scope-and-cross-temple-traces", (*ids(18, 5, 13, 15, 22), "ADV-27"), domain.scoped),
    ("scan-catalog-and-custody", ids(18, 3, 15, 22), domain.scan_scope),
    ("closest-grant-and-global-fallback", tagged(15), domain.closest_grant),
    ("count-clock-clamp", tagged(8, 10, 11), counts.count_clock),
    ("matched-blank-and-zero-counts", ids(22, 1, 8, 9, 11), counts.tally),
    ("effective-and-recorded-history", ids(23, 1, 10, 11, 14), domain.time_and_history),
    ("current-read-server-cutoff", ids(23, 1, 10, 11), domain.current_read_cutoff),
    ("fixed-model-trace", ids(24, 1, 2, 4, 6, 8, 9), generated.smoke),
    ("seeded-model-histories", ids(24, 1, 2, 4, 10, 11, 12), generated.run),
    ("seeded-custody-and-count-histories", ids(24, 1, 3, 7, 8, 9, 10, 11, 13), generated.custody_workflows),
    ("commissioning-complete-target", (*ids(25, 3, 4, 6, 19, 21), "ADV-15"), counts.open_replacement),
    ("commissioning-active-history", ids(25, 5, 19, 21), counts.active_opening_history),
    ("empty-opening-provenance-scope", ids(25, 7, 15, 21), counts.empty_opening_provenance),
    ("nonstorable-opening-provenance-scope", ids(25, 7, 15, 21), counts.nonstorable_opening_provenance),
    ("commissioning-closure-race", ids(25, 4, 5, 6, 19, 20, 21), schedules.opening_race),
    ("settlement-remainder-race", ids(26, 4, 13, 20), schedules.settlement_race),
    ("historical-and-gross-prefixes", ids(28, 1, 2, 10, 11, 14), domain.prefixes),
    ("bulk-and-transfer-overlap", ids(30, 4, 6, 20), schedules.concurrent_batch),
    ("database-detected-deadlock", ids(30, 1, 4, 6, 20), schedules.database_detected_deadlock),
    ("open-loan-recovery", ids(31, 3, 6, 11, 13, 15), lambda case: counts.recovery(case, lost=False)),
    ("recovery-unit-visibility", ids(31, 3, 13, 15), counts.recovery_unit_visibility),
    ("concurrent-return-recovery", ids(31, 3, 13, 20), schedules.recovery_race),
    ("recorded-loss-recovery", ids(32, 3, 6, 11, 13, 15), lambda case: counts.recovery(case, lost=True)),
    ("reversed-physical-loss-rediscovery", ids(32, 3, 6, 7, 8, 11, 13, 15), counts.rediscovery_after_reversal),
    ("legacy-running-balance", tagged(21), domain.legacy),
    ("projection-rebuild", tagged(1, 2, 3, 4, 5, 7, 8, 9, 10, 11, 12, 13, 14), lambda case: case.reconcile()),
)

DEFERRED = (
    ("durable-media-and-WAL-restore", ("INV-18", "ADV-02", "ADV-15"),
     "P3b/P3c publish required evidence and verify physical WAL/media cutoffs. P3a covers the ledger checkpoints."),
    ("draft-report-and-private-file-branches", ("ADV-18", "ADV-23", "ADV-30"),
     "P3b owns draft authorization, saved reports, and private files. P3c owns the timed backup/receipt peak."),
    ("approval-upload-draft-report-http-vectors", (),
     "P3b HTTP scope. P3a hashes the frozen request and basis vectors offline."),
)

P3B_CASES = (
    ("password-cookie-csrf-and-expiry", tagged(15, 25), p3b_auth.login_and_logout),
    ("cli-password-length-and-normalization", tagged(25), p3b_auth.reset_password_limits),
    ("fixed-window-concurrent-tenth", tagged(20, 25), p3b_auth.throttle),
    ("near-limit-unknown-login-buckets", tagged(25), p3b_auth.long_unknown_login),
    ("independent-login-and-network-buckets", tagged(25), p3b_auth.independent_throttle_buckets),
    ("operator-disable-enable-revokes-sessions", ids(21, 15, 24, 25), p3b_workflows.account_disable_enable),
    ("logout-versus-post-both-lock-orders", ids(21, 6, 15, 20, 25),
     lambda case: p3b_auth.revocation_orders(case, "logout")),
    ("cli-reset-versus-post-both-lock-orders", ids(21, 6, 15, 20, 25),
     lambda case: p3b_auth.revocation_orders(case, "reset")),
    ("grants-versus-post-both-lock-orders", ids(21, 6, 15, 20, 25),
     lambda case: p3b_auth.revocation_orders(case, "grants")),
    ("draft-ownership-and-retained-scope", ids(18, 6, 15, 26), p3b_workflows.draft_visibility),
    ("draft-update-kind-opacity", ids(18, 6, 15, 26), p3b_workflows.draft_edit_opacity),
    ("deleted-draft-update-replay", ids(18, 6, 15), p3b_workflows.deleted_draft_update_replay),
    ("draft-edit-delete-confirm-races", ids(29, 6, 15, 20, 26), p3b_workflows.draft_races),
    ("reviewed-adjustments-and-disposal", tagged(6, 15, 23), p3b_workflows.approvals),
    ("principal-bound-count-session", ids(18, 6, 8, 15), p3b_workflows.count_session_ownership),
    ("direct-count-confirmation-stage-five", tagged(6, 8, 15), p3b_workflows.count_confirmation_stage_five),
    ("approval-basis-unavailable-or-count-completed", tagged(6, 8, 23), p3b_workflows.approval_unavailable_basis),
    ("approval-proposal-stage-order", tagged(15, 23), p3b_workflows.approval_error_order),
    ("approval-clock-before-pin", tagged(6, 14, 23), p3b_workflows.approval_clock_before_pin),
    ("queued-draft-current-grants-version-session", ids(21, 6, 15, 20, 24, 26), p3b_workflows.queued_drafts),
    ("upload-validation-expiry-and-bytes", ids(16, 6, 15, 16, 17), p3b_delivery.upload_validation),
    ("evidence-direct-attach-grant", ids(19, 15, 16, 24), p3b_delivery.evidence_attach_grant),
    ("duplicate-evidence-digests", ids(16, 6, 16, 24), p3b_delivery.duplicate_evidence_digests),
    ("shared-digest-private-media-and-worker-fence", ids(19, 15, 16, 20, 24), p3b_delivery.media_and_fencing),
    ("unsupported-worker-payload", tagged(16, 24), p3b_delivery.incompatible_worker),
    ("worker-bounded-transient-backoff", ids(19, 15, 16, 24), p3b_delivery.transient_worker),
    ("saved-csv-snapshots-and-revocation", ("ADV-20", "ADV-23", *tagged(15, 16, 24, 26)), p3b_delivery.reports),
    ("report-replay-explicit-filter-visibility", ids(20, 6, 15, 24), p3b_delivery.report_filter_replay_visibility),
    ("report-replay-serial-filter-visibility", ids(20, 6, 15, 24), p3b_delivery.report_serial_filter_replay_visibility),
    ("csv-and-concurrent-bulk-posting", ids(30, 15, 16, 17, 20, 24), p3b_delivery.report_write_overlap),
    ("evidence-post-and-worker-recovery-smoke", ("ADV-02", "ADV-15", "ADV-16", *tagged(6, 16, 17, 18, 24)),
     p3b_delivery.recovery_smoke),
)
P3B_REQUIREMENTS = (
    *tagged(*range(1, 27)),
    *(f"ADV-{n:02}" for n in range(1, 33) if n != 17),
)
P3B_DEFERRED = (
    ("paired-capped-load", ("INV-06", "INV-10", "INV-11", "INV-15", "INV-20", "INV-24"),
     "P3c runs the paired primary and stress resource caps with comparative measurements and plans at depth."),
    ("timed-peak-with-backup", ("ADV-14", "ADV-20", "ADV-30"),
     "P3c runs the timed traffic, two 1,000-line posts, 20 images and overlapping WAL-aware backup."),
    ("decisive-release-transition-and-physical-restore", ("INV-18", "ADV-17", "ADV-02", "ADV-15", "ADV-16"),
     "P3c runs actual V1/V2 builds, a physical WAL/media watermark, both recovery gaps and RPO/RTO."),
)


def server_identity(conn):
    return conn.execute("""
        SELECT current_database(), inet_server_addr(), inet_server_port(), pg_postmaster_start_time()
    """).fetchone()


def contract(args):
    p3b = args.phase == "p3b"
    catalog = (*CASES, *P3B_CASES) if p3b else CASES
    requirements = P3B_REQUIREMENTS if p3b else (*INV, *ADV)
    report = Report(engine=args.engine, phase=args.phase,
                    requirements=(*requirements, "ADV-17") if p3b else requirements)
    reader = seed = None
    try:
        adapter = Adapter(args.engine_run or "") if p3b else None
        client = Client(args.base_url)
        reader = Reader(args.read_dsn)
        report.postgres = reader.version
        seed = connect(args.seed_dsn)
        with reader.snapshot():
            read_identity = tuple(reader.one("""
                SELECT current_database(),inet_server_addr(),inet_server_port(),pg_postmaster_start_time()
            """).values())
        require(read_identity == server_identity(seed), "read and seed DSNs must target the same fixture database")
        prepare(seed)
        for name, coverage, action in catalog:
            entry = CaseReport(name, coverage)
            report.cases.append(entry)
            started = time.monotonic()
            try:
                action(Case(entry, client, reader, seed, args.seed_dsn, adapter))
            except (AssertionError, ValueError, LookupError, TypeError, AttributeError, RuntimeError, OSError, http.client.HTTPException, psycopg.Error) as error:
                entry.failure = f"{type(error).__name__}: {error}"
            finally:
                entry.elapsed_seconds = round(time.monotonic() - started, 3)
            print(f"{'FAIL' if entry.error else 'PASS'} {name}", file=sys.stderr, flush=True)
        for name, coverage, reason in P3B_DEFERRED if p3b else DEFERRED:
            report.cases.append(CaseReport(name, coverage, skip=reason))
    except (ValueError, OSError, psycopg.Error) as error:
        # Deliberately keep DSNs, credentials and command inputs out of setup error reports.
        detail = str(error) if isinstance(error, (ValueError, Violation)) else type(error).__name__
        report.cases.append(CaseReport("fixture-setup", (), failure=detail))
    finally:
        if seed is not None:
            seed.close()
        if reader is not None:
            reader.conn.close()
    missing = set(requirements) - {item for case in report.cases if not case.skip for item in case.coverage}
    if missing:
        report.cases.append(CaseReport("coverage", (), failure="Unexecuted IDs: " + ", ".join(sorted(missing))))
    report.write(args.report_dir)
    results = report.results()
    counts = ("passed", "failed", "skipped", "allowed", "denied", "assertions", "retries", "reconciliationFailures")
    print(json.dumps({key: results[key] for key in counts}))
    return int(bool(results["failed"]))


def generate(args):
    if args.data is None:
        results = manifest(args.scale, args.history)
    else:
        with args.data.open("wb") as stream:
            results = manifest(args.scale, args.history, stream=stream)
    results["schemaSha256"] = hashlib.sha256((ROOT / "docs/project/contract/schema.sql").read_bytes()).hexdigest()
    output = json.dumps(results, indent=2, sort_keys=True) + "\n"
    if args.manifest:
        args.manifest.write_text(output, encoding="utf-8")
    else:
        print(output, end="")
    return 0


def main(argv=None):
    parser = argparse.ArgumentParser(prog="python -m p3a")
    commands = parser.add_subparsers(dest="command", required=True)
    gate = commands.add_parser("contract", help="run against a disposable engine and fresh canonical database")
    gate.add_argument("--base-url", required=True)
    gate.add_argument("--read-dsn", required=True)
    gate.add_argument("--seed-dsn", required=True)
    gate.add_argument("--report-dir", type=Path, default=ROOT / "prototypes/shared/reports")
    gate.add_argument("--engine", help="engine name and version recorded as supplied")
    gate.add_argument("--phase", choices=("p3a", "p3b"), default="p3a")
    gate.add_argument("--engine-run", default=os.environ.get("P3B_ENGINE_RUN"),
                      help="absolute path to the P3b control wrapper (or P3B_ENGINE_RUN)")
    gate.set_defaults(run=contract)
    smoke = commands.add_parser("production-smoke", help="check the hooks-off production boundary")
    checks = smoke.add_subparsers(dest="check", required=True)
    refusal = checks.add_parser("refusal", help="assert production up rejects hooks before leaving containers")
    refusal.add_argument("--engine-run", default=os.environ.get("P3B_ENGINE_RUN"))
    refusal.add_argument("--stack-prefix", required=True, help="selected engine's Docker container prefix pattern")
    refusal.set_defaults(run=p3b_production.refusal)
    http = checks.add_parser("http", help="check real production login, receipt, expiry and throttle")
    http.add_argument("--base-url", required=True)
    http.add_argument("--read-dsn", required=True)
    http.add_argument("--seed-dsn", required=True)
    http.set_defaults(run=p3b_production.http)
    seed = commands.add_parser("generate", help="generate a deterministic exact manifest and optional NDJSON")
    seed.add_argument("--scale", choices=(1, 10, 100), type=int, required=True)
    seed.add_argument("--history", action="store_true")
    seed.add_argument("--data", type=Path)
    seed.add_argument("--manifest", type=Path)
    seed.set_defaults(run=generate)
    args = parser.parse_args(argv)
    return args.run(args)


if __name__ == "__main__":
    sys.exit(main())
