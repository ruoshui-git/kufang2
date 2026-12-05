import json

import pytest
from conftest import basis, item, put, room, target, uid, write_register

from uploads_v2.cli import main
from uploads_v2.client import APIError
from uploads_v2.model import stable
from uploads_v2.reconcile import read_items, reconcile
from uploads_v2.source import register_rows


def reg(
    entry, *, code="SYNTH-X", location="A", qty="0.300003", unit="lb", status="imported"
):
    return {
        "entry_id": entry,
        "状态": status,
        "房间": location,
        "Item 编号": code,
        "线上数量(本房间)": qty,
        "单位(线上)": unit,
    }


def head(entry, revision=1):
    return {
        "id": stable("observation", "COL", entry),
        "revision": revision,
        "sourceRevision": "src",
    }


def acceptance(entry, status="imported", revision=1, needs_review=False):
    return {
        "id": head(entry)["id"],
        "status": status,
        "revision": revision,
        "needsReview": needs_review,
    }


def test_duplicate_register_balances_count_once_observations_count_independently(batch):
    entries = ("OBS-1", "OBS-2", "OBS-3")
    batch.review["entries"] = {entry: {"collection": "COL"} for entry in entries}
    write_register(
        batch.register,
        [
            reg("OBS-1"),
            reg("OBS-2"),
            reg("OBS-3", code="", qty="", unit="", status="photo_supplement"),
        ],
    )
    payload = {
        "data": {
            "observations": [
                acceptance("OBS-1"),
                acceptance("OBS-2"),
                acceptance("OBS-3", status="photo-only"),
            ]
        }
    }
    state = basis(
        [
            room(
                uid(2),
                target(uid(2), uid(12), "0.200001"),
                target(uid(20), uid(12), "0.100002", condition="damaged"),
            ),
            room(uid(3)),
        ],
        [item(uid(12), "SYNTH-X", "lb")],
        observations=[head(entry) for entry in entries],
    )
    report = reconcile(
        register_rows(batch.register.read_bytes()), batch.review, [payload], None, state
    )
    assert report == {
        "schemaVersion": 1,
        "matched": True,
        "items": 1,
        "rooms": 2,
        "stockPairs": {"register": 1, "native": 1, "repeatedEqualRows": 1},
        "totalsByUnit": {"lb": {"register": "0.300003", "native": "0.300003"}},
        "observations": {
            "register": {"imported": 2, "photo-only": 1},
            "native": {"imported": 2, "photo-only": 1},
        },
        "gaps": {},
    }


@pytest.mark.parametrize("has_stock", [True, False])
def test_live_reconcile_coalesces_canonical_code_and_alias_in_the_same_room(
    batch, has_stock
):
    entries = ("CANONICAL", "ALIAS")
    batch.review["entries"] = {entry: {"collection": "COL"} for entry in entries}
    amount = "2" if has_stock else "0"
    register = [
        reg(entries[0], code="SYNTH-X", qty=amount, unit="ea"),
        reg(entries[1], code="OLD-X", qty=amount, unit="ea"),
    ]
    native = item(uid(12), "SYNTH-X", aliases=["OLD-X"])
    targets = [target(uid(2), uid(12), amount)] if has_stock else []
    successful_selectors = []

    class Client:
        def basis(self, selection):
            catalog = selection["catalog"]
            if len(catalog) > 1:
                raise APIError(422, "INVALID_FIELD", "/catalog/1")
            successful_selectors.extend(catalog)
            return basis(
                [room(uid(2), *targets), room(uid(3))] if selection["roomIds"] else [],
                [native] if catalog else [],
                observations=(
                    [head(entry) for entry in entries]
                    if selection["observationIds"]
                    else []
                ),
            )

    result = reconcile(
        register,
        batch.review,
        [{"observations": [acceptance(e) for e in entries]}],
        Client(),
    )
    assert result["matched"]
    assert result["stockPairs"] == {
        "register": 1,
        "native": int(has_stock),
        "repeatedEqualRows": 1,
    }
    assert result["totalsByUnit"]["ea"] == {"register": amount, "native": amount}
    assert result["observations"]["native"] == {"imported": 2}
    assert len(successful_selectors) == 1
    assert ("id" if has_stock else "code") in successful_selectors[0]


def test_live_lookup_batches_a_large_register_and_isolates_missing_codes():
    codes = ["A-ALIAS", "A-CANON", "B-MISSING", *[f"C-{i:04}" for i in range(1200)]]
    natives = {code: item(uid(i + 10), code) for i, code in enumerate(codes[3:])}
    shared = item(uid(1), "A-CANON", aliases=["A-ALIAS"])
    natives.update({"A-CANON": shared, "A-ALIAS": shared})
    calls = []

    class Client:
        def basis(self, selection):
            selectors = selection["catalog"]
            calls.append(len(selectors))
            assert len(selectors) <= 1000
            rows = []
            for index, selector in enumerate(selectors):
                if selector["code"] not in natives:
                    raise APIError(404, "NOT_FOUND")
                row = natives[selector["code"]]
                if row in rows:
                    raise APIError(422, "INVALID_FIELD", f"/catalog/{index}")
                rows.append(row)
            return basis([], rows)

    catalog = read_items(set(), {("item", "code", code) for code in codes}, Client())
    assert len(catalog) == 1201
    assert calls[0] == 1000
    assert len(calls) < 30


def test_live_lookup_does_not_split_an_unrelated_api_failure():
    calls = []

    class Client:
        def basis(self, selection):
            calls.append(selection)
            raise APIError(422, "INVALID_FIELD", "/catalog/0/code")

    with pytest.raises(APIError, match="INVALID_FIELD"):
        read_items(set(), {("item", "code", "A"), ("item", "code", "B")}, Client())
    assert len(calls) == 1
    assert len(calls[0]["catalog"]) == 2


def test_reconcile_cli_needs_accepted_artifacts_even_with_saved_basis(batch, capfd):
    first, second = "ENTRY-A", "ENTRY-B"
    batch.review["entries"] = {
        entry: {"collection": "COL"} for entry in (first, second)
    }
    write_register(batch.register, [reg(first), reg(second)])
    put(batch.mapping, batch.review)
    saved = batch.root / "basis.json"
    put(
        saved,
        basis(
            [room(uid(2), target(uid(2), uid(12), "0.300003")), room(uid(3))],
            [item(uid(12), "SYNTH-X", "lb")],
            observations=[head(first), head(second, 2)],
        ),
    )
    applied, status = batch.root / "apply.json", batch.root / "status.json"
    put(applied, {"data": {"observations": [acceptance(first), acceptance(second)]}})
    put(status, {"data": {"observations": [acceptance(second, revision=2)]}})
    args = [
        "reconcile",
        "--register",
        str(batch.register),
        "--mapping",
        str(batch.mapping),
        "--basis-file",
        str(saved),
    ]

    assert main(args) == 3
    assert json.loads(capfd.readouterr().out)["gaps"] == {
        "missing_accepted_observation_status": 2
    }
    assert main([*args, "--accepted", str(applied)]) == 3
    assert json.loads(capfd.readouterr().out)["gaps"] == {
        "stale_accepted_observation_status": 1
    }
    assert main([*args, "--accepted", str(applied), "--accepted", str(status)]) == 0
    assert json.loads(capfd.readouterr().out)["observations"]["native"] == {
        "imported": 2
    }


def test_conflicts_and_gaps_are_aggregated_without_identifiers(batch):
    entries = ("ONE", "TWO", "THREE", "FOUR")
    batch.review["entries"] = {entry: {"collection": "COL"} for entry in entries}
    write_register(
        batch.register,
        [
            reg("ONE"),
            reg("TWO", qty="0.300004"),
            reg("THREE", status="unhandled", code="", qty=""),
            reg("FOUR", location="NO-ROOM", status="deferred", qty=""),
        ],
    )
    state = basis(
        [
            room(
                uid(2),
                target(uid(2), uid(12), "0.300003"),
                target(uid(2), uid(13), "2"),
            ),
            room(uid(3)),
        ],
        [item(uid(12), "SYNTH-X", "lb"), item(uid(13), "CATALOGUE-ONLY")],
        observations=[head("ONE", 2), head("TWO"), head("THREE"), head("FOUR")],
    )
    report = reconcile(
        register_rows(batch.register.read_bytes()),
        batch.review,
        [
            {
                "observations": [
                    acceptance("ONE"),
                    acceptance("TWO", "photo-only", needs_review=True),
                    acceptance("THREE", "pending"),
                    acceptance("FOUR", "deferred"),
                ]
            },
        ],
        None,
        state,
    )
    assert report["gaps"] == {
        "catalogue_only_balance": 1,
        "conflicting_or_invalid_balance_pairs": 1,
        "observation_status_mismatch": 2,
        "observations_needing_review": 1,
        "stale_accepted_observation_status": 1,
        "unhandled_register_observation_status": 1,
        "unmapped_register_room": 1,
    }
    assert report["totalsByUnit"] == {
        "ea": {"register": "0", "native": "2"},
        "lb": {"register": "0", "native": "0.300003"},
    }
    assert not any(entry in repr(report) for entry in entries)


def test_big_register_balance_aggregates_multiple_lots_exactly(batch):
    batch.review["entries"] = {"E": {"collection": "COL"}}
    write_register(batch.register, [reg("E", qty="1999999999999999.000002")])
    state = basis(
        [
            room(
                uid(2),
                target(uid(2), uid(12), "999999999999999.000001", lot=uid(90)),
                target(uid(2), uid(12), "999999999999999.999999", lot=uid(91)),
            ),
            room(uid(3), target(uid(3), uid(12), "1")),
        ],
        [item(uid(12), "SYNTH-X", "lb", tracking="lot")],
        observations=[head("E")],
    )
    report = reconcile(
        register_rows(batch.register.read_bytes()),
        batch.review,
        [{"observations": [acceptance("E")]}],
        None,
        state,
    )
    assert report["totalsByUnit"]["lb"] == {
        "register": "1999999999999999.000002",
        "native": "2000000000000000",
    }
    assert report["gaps"] == {"catalogue_only_balance": 1, "quantity_mismatch": 1}
