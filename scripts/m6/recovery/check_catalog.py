"""Exercise recovery span publication and expiry as the physical SQL role."""

import json
from pathlib import Path
import subprocess
import tempfile
import unittest
from uuid import uuid4

import backup


REPOSITORY = str(uuid4())
LABELS = [f"2026110{day}-000000F" for day in range(1, 6)]
RETURNING, FIRST_ONLY, SECOND_ONLY = ("a" * 64, "b" * 64, "c" * 64)


def publish(inventory, day, *digests, hour=0):
    inventory.write_text("".join(f"{n},{digest},blob,1\n" for n, digest in enumerate(digests)))
    point, hold = str(uuid4()), str(uuid4())
    backup.acquire_hold(hold, "checkpoint")
    try:
        backup.publish_catalog(
            {"id": point, "cutoffAt": f"2026-11-0{day}T{hour:02}:00:00Z", "baseLabel": LABELS[day - 1]},
            inventory, backup.db("SELECT pg_current_snapshot();"),
            {"repositoryId": REPOSITORY, "digest": "0" * 64, "bytes": 1}, hold,
        )
    finally:
        backup.release_hold(hold)
    return point


def expire(*labels):
    hold = str(uuid4())
    backup.acquire_hold(hold, "retention")
    try:
        result = subprocess.run(
            ["python3", backup.__file__, "retention-roots", hold],
            input=json.dumps(labels), text=True, stdout=subprocess.PIPE, check=True,
        )
        # psql emits an empty result line for the advisory lock before COPY.
        return set(result.stdout.strip().splitlines())
    finally:
        backup.release_hold(hold)


def spans():
    return backup.db("""
        SELECT left(digest, 1), from_cutoff::date, until_cutoff::date
        FROM kufang.m6_recovery_root_span
        ORDER BY digest, from_cutoff;
    """).splitlines()


class RecoveryCatalogCheck(unittest.TestCase):
    def test_returning_digest_stays_protected_across_expiry(self):
        directory = self.enterContext(tempfile.TemporaryDirectory())
        inventory = Path(directory) / "inventory.csv"
        publish(inventory, 1, RETURNING, FIRST_ONLY)
        second = publish(inventory, 2, RETURNING, RETURNING, SECOND_ONLY)
        with self.assertRaisesRegex(backup.BackupError, r"\(22000\)"):
            publish(inventory, 1, FIRST_ONLY, hour=12)
        third = publish(inventory, 3)
        fourth = publish(inventory, 4, RETURNING)
        self.assertEqual(spans(), [
            "a|2026-11-01|2026-11-02", "a|2026-11-04|",
            "b|2026-11-01|2026-11-01", "c|2026-11-02|2026-11-02",
        ])
        self.assertEqual(expire(*LABELS[1:4]), {
            f"point,{second}", f"point,{third}", f"point,{fourth}", f"oldest,{second}",
            f"blob,{RETURNING}", f"blob,{SECOND_ONLY}",
        })
        self.assertEqual(spans(), ["a|2026-11-01|2026-11-02", "a|2026-11-04|", "c|2026-11-02|2026-11-02"])
        self.assertEqual(expire(*LABELS[2:4]), {
            f"point,{third}", f"point,{fourth}", f"oldest,{third}", f"blob,{RETURNING}",
        })
        self.assertEqual(spans(), ["a|2026-11-04|"])
        self.assertEqual(expire(LABELS[4]), {f"blob,{RETURNING}"})
        self.assertEqual(spans(), ["a|2026-11-04|"])
        publish(inventory, 5)
        self.assertEqual(spans(), ["a|2026-11-04|2026-11-04"])


if __name__ == "__main__":
    unittest.main()
