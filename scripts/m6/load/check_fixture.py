#!/usr/bin/env python3
"""Focused V1 fixture and HTTP smoke. No warmup, timed offers, backup, or release transition."""
import argparse
from dataclasses import replace
import json
import sys
import tempfile
import time

sys.dont_write_bytecode = True

from fixture import ACTORS, Fixture
from http_client import Session
from run import capture_plans
from stack import Stack, revision
from workload import Offer, Workload

SCOPED_CLASSES = ("holdings", "balance", "historical", "receipt", "transfer", "issue",
                  "checkout", "settlement", "count", "csv", "image", "bulk")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--revision", default="29e16b6", help="committed revision for a fresh fixture build")
    parser.add_argument("--local-v1-image", help="reuse an exact locally tagged S2 V1 build")
    args = parser.parse_args()
    if args.local_v1_image and revision(args.revision) != revision("29e16b6"):
        parser.error("the local V1 image can only be used with the V1 revision")
    start = time.monotonic()
    with tempfile.TemporaryDirectory(prefix="kufang2-m6-s2-fixture-") as temp:
        stack = Stack(temp, "load")
        try:
            if args.local_v1_image:
                image = args.local_v1_image
                if not image.startswith("kufang2-m6-s2-"):
                    parser.error("local image must belong to S2")
                config = json.loads(stack.docker("image", "inspect", image, capture_output=True).stdout)[0]["Config"]
                if (config["Labels"].get("net.kufang.s2.revision") != revision("29e16b6")
                        or "P3B_PROFILE=production-test" not in config["Env"]):
                    parser.error("local image must be the exact production-test V1 build")
            else:
                image = stack.build(args.revision, "production-test")
            stack.configure(image)
            stack.start_database()
            stack.start_app()
            fixture = Fixture(1)
            fixture.seed(stack)
            print(f"seed: {fixture.verify_seed(stack)}", flush=True)
            sessions = {name: Session(stack.origin, name, fixture.password) for name in ACTORS}
            workload = Workload(fixture, sessions)
            workload.setup_loans()
            workload.controls()
            settlement = next(iter(workload.settlement_plan))
            for index, operation in enumerate(SCOPED_CLASSES):
                login = "viewer" if index < 3 else "admin"
                offer = Offer(index + 50_000, 0, operation, login)
                if operation == "settlement":
                    offer = replace(offer, index=settlement)
                outcome = workload.run(offer, time.monotonic())
                if outcome.error:
                    raise AssertionError(f"{operation}: {outcome.error}")
                print(f"focused {operation}: {len(outcome.requests)} HTTP requests", flush=True)
            result, _ = workload.reconcile(stack)
            plan_count = len(capture_plans(stack, workload))
            stack.sql("DELETE FROM stock_delta WHERE id=(SELECT max(id) FROM stock_delta);")
            try:
                workload.reconcile(stack)
            except AssertionError as error:
                if "signed stock legs: 1 absent" not in str(error):
                    raise
            else:
                raise AssertionError("Omitting a real stock leg did not falsify the oracle")
            print(f"fixture passed: {len(SCOPED_CLASSES)} offer classes, {len(workload.cases)} controls, "
                  f"{plan_count} query plan classes, {result} ({time.monotonic() - start:.2f}s)")
        finally:
            stack.close()


if __name__ == "__main__":
    main()
