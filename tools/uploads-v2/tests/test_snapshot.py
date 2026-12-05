import json
from base64 import b64decode
from hashlib import md5, sha256
from pathlib import Path

import pytest
from conftest import put, snapshot, write_register

from uploads_v2 import cli
from uploads_v2.model import file_sha, stable
from uploads_v2.planner import plan_batch
from uploads_v2.source import load_inputs

PNG = b64decode(
    "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+XoXkAAAAASUVORK5CYII="
)


@pytest.fixture
def seed_inputs(tmp_path):
    root = tmp_path / "uploads"
    store = tmp_path / "store"
    register = root / "register/kufang-register.csv"
    catalog = root / "catalog-exports/fixture/catalog.json"
    projection = root / "batches/source/runs/snapshot.json"
    reconciliation = root / "reconciliation/reconcile.json"
    history = tmp_path / "history.json"
    archive = root / "batches/archive/review.json"
    out = tmp_path / "seed"
    current_digest = sha256(PNG).hexdigest()
    original = PNG + b"synthetic Original"
    original_digest = sha256(original).hexdigest()
    for asset, value in ((PNG, current_digest), (original, original_digest)):
        path = store / "originals" / value[:2] / (value + ".png")
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(asset)

    def item(code, unit, *, retired=False, cover=None, lot=False):
        return {
            "item_code": code,
            "item_name": f"Synthetic {code}",
            "stock_uom": unit,
            "disabled": retired,
            "ti_import_ref": f"seed-{code}",
            "item_group": "Samples",
            "description": "Synthetic note",
            "image": cover,
            "has_batch_no": lot,
            "has_serial_no": False,
        }

    items = [
        item("COUNT", "Nos", cover="/private/cover.png"),
        item("WEIGHT", "Pound", lot=True),
        item("RETIRED", "Nos", retired=True),
    ]
    room_balances = {
        "A-DIRECT": [{"item_code": "COUNT", "qty": 3, "batch_no": None}],
        "B": [
            {"item_code": "WEIGHT", "qty": "1.2", "batch_no": "LOT-A"},
            {"item_code": "WEIGHT", "qty": "0.05", "batch_no": "LOT-B"},
        ],
        "C": [],
    }
    source_balances = {
        "COUNT": [{"warehouse": "A-DIRECT", "qty": 3}],
        "WEIGHT": [{"warehouse": "B", "qty": "1.25"}],
    }
    catalog_data = {
        "taken_at": "20261001T123456Z",
        "items": [
            {
                **row,
                "category": row["item_group"],
                "notes": row["description"],
                "photo_count": int(bool(row["image"])),
                "balances": source_balances.get(row["item_code"], []),
            }
            for row in items
        ],
    }
    put(catalog, catalog_data)
    signature = {
        "package_sha256": "1" * 64,
        "stock_intent_sha256": "2" * 64,
        "stock_mode": "initial_count",
    }
    put(projection.with_name("verify.json"), {**signature, "ok": True})
    put(
        projection,
        {
            **signature,
            "items": items,
            "item_groups": [{"name": "Samples", "parent_item_group": None}],
            "warehouses": [
                {
                    "name": name,
                    "label": name,
                    "kind": kind,
                    "parent": parent,
                    "direct": direct,
                }
                for name, kind, parent, direct in (
                    ("TEMPLE", "area", None, False),
                    ("A", "room", "TEMPLE", False),
                    ("A-DIRECT", "room", "A", True),
                    ("B", "room", "TEMPLE", False),
                    ("C", "room", "TEMPLE", False),
                )
            ],
            "initial_count": {
                "rooms": {
                    key: {"balances": rows} for key, rows in room_balances.items()
                }
            },
            "bins": [
                {
                    "item_code": code,
                    "warehouse": row["warehouse"],
                    "actual_qty": row["qty"],
                }
                for code, rows in source_balances.items()
                for row in rows
            ],
            "files": [
                {
                    "attached_to_name": "COUNT",
                    "attached_to_field": "image",
                    "file_name": "cover.png",
                    "file_url": "/private/cover.png",
                    "content_hash": md5(PNG, usedforsecurity=False).hexdigest(),
                },
                {"attached_to_field": "ti_image_variant"},
            ],
            "batches": [
                {"name": name, "item": "WEIGHT", "expiry_date": date}
                for name, date in (("LOT-A", "2027-01-01"), ("LOT-B", "2027-02-01"))
            ],
        },
    )
    register.parent.mkdir(parents=True)
    write_register(
        register,
        [
            {
                "entry_id": "entry-a",
                "房间": "Capture A",
                "状态": "imported",
                "批次": "archive",
                "Item 编号": "COUNT",
                "线上数量(本房间)": "3",
                "单位(线上)": "Nos",
                "原始标题": "Sample",
            },
            {"entry_id": "entry-b", "状态": "deferred"},
            {"状态": "no_capture_source", "Item 编号": "WEIGHT"},
        ],
    )
    put(
        reconciliation,
        {
            "catalog_used": catalog.relative_to(root).as_posix(),
            "no_capture_source": [{"item_code": "WEIGHT"}],
            "entries": [
                {
                    "entry_id": "entry-a",
                    "collection_id": "col-a",
                    "item_id": "cap-a",
                    "status": "imported",
                    "item_code": "COUNT",
                    "warehouse": "A-DIRECT",
                    "live_balance": 3,
                },
                {
                    "entry_id": "entry-b",
                    "collection_id": "col-b",
                    "item_id": "cap-b",
                    "status": "deferred",
                },
            ],
        },
    )
    for suffix in ("a", "b"):
        put(
            root / f"capture/synthetic/collections/col-{suffix}.json",
            {
                "collection": {
                    "id": f"col-{suffix}",
                    "name": f"Synthetic {suffix}",
                    "revision": 2,
                },
                "entries": [
                    {
                        "id": f"entry-{suffix}",
                        "collection_id": f"col-{suffix}",
                        "item_id": f"cap-{suffix}",
                        "revision": 1,
                    }
                ],
            },
        )
        put(
            root / f"capture/synthetic/items/cap-{suffix}.json",
            {
                "item": {"id": f"cap-{suffix}"},
                "photos": [
                    {
                        "id": f"photo-{suffix}",
                        "item_id": f"cap-{suffix}",
                        "sha256": current_digest if suffix == "a" else original_digest,
                    }
                ]
                + (
                    [{"id": "missing", "item_id": "cap-a", "sha256": "f" * 64}]
                    if suffix == "a"
                    else []
                ),
            },
        )
    put(
        root / "ledger/capture-ledger.json",
        {"entries": [{"entry_id": "entry-a", "batch": "archive"}]},
    )
    put(archive, {"reviewed": True})
    put(history, {"archive": ["review.json"]})
    args = [
        "--config-file",
        str(tmp_path / "absent-config"),
        "snapshot",
        "--uploads-root",
        str(root),
        "--catalog",
        str(catalog),
        "--projection",
        str(projection),
        "--reconciliation",
        str(reconciliation),
        "--photo-store",
        str(store),
        "--history-review",
        str(history),
        "--out",
        str(out),
    ]
    return args, out, root, store, projection, catalog, original_digest


def test_snapshot_cli_builds_plannable_complete_room_groups(
    seed_inputs, monkeypatch, capfd
):
    args, out, root, store, _, _, original_digest = seed_inputs
    original_inputs = snapshot(root), snapshot(store)
    monkeypatch.setattr("uploads_v2.snapshot.MAX_BASIS_ROOMS", 1)

    def require_offline(*_args):
        pytest.fail("snapshot must not load intake credentials")

    monkeypatch.setattr(cli, "credentials", require_offline)
    assert cli.main(args) == 0
    report = json.loads(capfd.readouterr().out)
    assert report["rooms"] == report["parts"] == 3
    assert report["mappedObservations"] == 1
    assert report["positivePairs"] == 2
    assert report["registerPositivePairs"] == 1
    assert report["totalsByUnit"] == {"ea": "3", "lb": "1.25"}
    assert report["registerTotalsByUnit"] == {"ea": "3"}
    assert report["skips"] == 4
    assert report["catalogMedia"] == 1
    assert report["unexplainedStockPairs"] == 0
    assert report["dispositionsByReason"] == {
        "capture_original_bytes_unavailable": 1,
        "capture_original_without_reviewed_observation_parent": 1,
        "observation_without_reviewed_current_room": 1,
        "quantity_absent_from_register_no_capture_source": 1,
    }
    assert (out.stat().st_mode & 0o777) == 0o700
    refs = json.loads((out / "reference-only-originals.private.json").read_bytes())
    assert file_sha(out / refs[original_digest]["path"]) == original_digest
    manifest = json.loads((out / "snapshot-manifest.private.json").read_bytes())
    assert manifest["summary"] == report
    plans = []
    for part in manifest["parts"]:
        path = out / part["path"]
        inputs = load_inputs(
            path, out / "register.private.csv", path / "mapping.json", None
        )
        offline = json.loads((path / "offline-basis.private.json").read_bytes())
        bundle = plan_batch(inputs, part["version"], part["partRef"], None, offline)
        assert bundle["reviewDigest"] == part["offlineReviewDigest"]
        plans.append(bundle["plan"])
        assert all(
            file_sha(Path(evidence["path"])) == value
            for value, evidence in bundle["evidenceFiles"].items()
        )
    rooms = [room for plan in plans for room in plan["rooms"]]
    assert [len(room["targets"]) for room in rooms] == [1, 2, 0]
    assert all(room["action"] == "replace" for room in rooms)
    assert len(plans[0]["evidenceLinks"]) == 1
    assert plans[0]["media"][0]["role"] == "cover"
    assert any(
        change["id"] == stable("item", "seed-RETIRED")
        and change["values"].get("retired")
        for change in plans[-1]["catalog"]
    )
    assert original_inputs == (snapshot(root), snapshot(store))

    assert cli.main(args) == 1
    assert "already exists" in json.loads(capfd.readouterr().out)["error"]["message"]
    assert manifest == json.loads((out / "snapshot-manifest.private.json").read_bytes())


@pytest.mark.parametrize("wrong_source", ["catalog", "verify"])
def test_snapshot_refuses_inconsistent_stock_inputs(seed_inputs, wrong_source, capfd):
    args, out, _, _, projection, catalog, _ = seed_inputs
    if wrong_source == "catalog":
        data = json.loads(catalog.read_bytes())
        data["items"][0]["balances"][0]["qty"] = 4
        put(catalog, data)
    else:
        put(projection.with_name("verify.json"), {"ok": False})
    assert cli.main(args) == 1
    assert json.loads(capfd.readouterr().out)["error"]["code"] == "SNAPSHOT_MISMATCH"
    assert not out.exists()
