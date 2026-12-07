import json
import unittest
from unittest.mock import patch

from drill import reconcile


class ReconciliationTests(unittest.TestCase):
    def test_requires_each_stock_leg_and_holding_exactly_once(self):
        state = {
            "legs": [["2", 1, 1, "west", "item", "fit", None, None, 3],
                     ["10", 1, 1, "west", "item", "fit", None, None, -1]],
            "stock": [["west", "fit", None, None, 2]],
            "prefixes": True, "loan": 1, "loanLegs": 1, "receipts": 2, "events": 2, "audits": 2,
            "jobs": {"done": 1},
        }
        args = ("fixture-db", {"10": ("west", -1), "2": ("west", 3)}, "item", "allocation",
                {"west": 2}, {"done": 1})
        with patch("drill.query", return_value=json.dumps(state)):
            reconcile(*args)

        for key, extra in (
            ("legs", state["legs"][0]),
            ("stock", state["stock"][0]),
            ("stock", ["west", "damaged", None, None, 0]),
        ):
            duplicate = state | {key: [*state[key], extra]}
            with self.subTest(key=key), patch("drill.query", return_value=json.dumps(duplicate)):
                with self.assertRaisesRegex(RuntimeError, "restored ledger, holding, or prefix"):
                    reconcile(*args)


if __name__ == "__main__":
    unittest.main()
