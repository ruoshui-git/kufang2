import json
import struct
from base64 import b64decode
from hashlib import md5, sha256
from pathlib import Path
from zipfile import ZIP_BZIP2, ZIP_DEFLATED, ZIP_STORED, ZipFile
from zlib import crc32

import pytest
from conftest import put, snapshot, write_register

from uploads_v2 import cli
from uploads_v2.model import MAX_BODY, InputError, canonical, file_sha, stable
from uploads_v2.planner import plan_batch
from uploads_v2.snapshot import MIN_APPLY_OVERHEAD
from uploads_v2.snapshot_media import compare_candidates
from uploads_v2.source import load_inputs, register_rows

PNG = b64decode(
    "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGPwrdsIAAKYAX0NqDTzAAAAAElFTkSuQmCC"
)


@pytest.fixture
def seed_inputs(tmp_path):
    return build_seed_inputs(tmp_path)


def build_seed_inputs(tmp_path):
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
                "attachments": (
                    [{"file_url": row["image"], "sha256": current_digest}]
                    if row["image"]
                    else []
                ),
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


@pytest.mark.parametrize(
    ("field", "value"),
    [
        ("image", "/private/replaced-cover.png"),
        ("file_url", "/private/stale.png"),
        ("file_name", "stale.png"),
        ("name", "current-file-id-missing-from-projection"),
        ("content_hash", "a" * 32),
        ("sha256", "a" * 64),
    ],
)
def test_snapshot_rejects_stale_media_even_when_acknowledged(
    seed_inputs, field, value, capfd
):
    args, out, _, _, _, catalog, _ = seed_inputs
    data = json.loads(catalog.read_bytes())
    row = data["items"][0]
    if field == "image":
        row[field] = value
    else:
        row["attachments"][0][field] = value
    put(catalog, data)
    assert cli.main(args) == 1
    assert json.loads(capfd.readouterr().out)["error"]["code"] == "SNAPSHOT_MISMATCH"
    assert not out.exists()
    assert cli.main([*args, "--accept-projected-media"]) == 1
    assert json.loads(capfd.readouterr().out)["error"]["code"] == "SNAPSHOT_MISMATCH"
    assert not out.exists()


def test_snapshot_rejects_stale_gallery_with_matching_cover_and_attachment_count(
    seed_inputs, capfd
):
    args, out, _, _, projection, catalog, _ = seed_inputs
    projected = json.loads(projection.read_bytes())
    gallery = {
        **projected["files"][0],
        "attached_to_field": None,
        "file_name": "gallery.png",
        "file_url": "/private/gallery.png",
        "content_hash": md5(
            PNG + b"synthetic Original", usedforsecurity=False
        ).hexdigest(),
    }
    projected["files"].append(gallery)
    put(projection, projected)
    data = json.loads(catalog.read_bytes())
    data["items"][0]["photo_count"] = 2
    data["items"][0]["attachments"].append({**gallery, "content_hash": "a" * 32})
    put(catalog, data)
    assert cli.main(args) == 1
    assert json.loads(capfd.readouterr().out)["error"]["code"] == "SNAPSHOT_MISMATCH"
    assert not out.exists()


@pytest.mark.parametrize("keep_cover", [False, True])
def test_snapshot_requires_acknowledgement_for_unidentified_media(
    seed_inputs, keep_cover, capfd
):
    args, out, _, _, projection, catalog, _ = seed_inputs
    data = json.loads(catalog.read_bytes())
    row = data["items"][0]
    del row["attachments"]
    if keep_cover:
        row["photo_count"] = 2
        projected = json.loads(projection.read_bytes())
        projected["files"].append(
            {
                **projected["files"][0],
                "file_name": "gallery.png",
                "file_url": "/private/gallery.png",
                "content_hash": md5(
                    PNG + b"synthetic Original", usedforsecurity=False
                ).hexdigest(),
            }
        )
        put(projection, projected)
    else:
        del row["image"]
    put(catalog, data)
    assert cli.main(args) == 1
    assert json.loads(capfd.readouterr().out)["error"]["code"] == "PROJECTED_MEDIA"
    assert not out.exists()
    assert cli.main([*args, "--accept-projected-media"]) == 0
    report = json.loads(capfd.readouterr().out)
    assert report["projectedUnverifiedMediaItems"] == 1
    assert report["skips"] == 5
    crosswalk = json.loads((out / "crosswalk.private.json").read_bytes())
    assert any(
        gap["disposition"] == "projected, unverified against current"
        for gap in crosswalk["dispositions"]
    )


@pytest.mark.parametrize(
    ("input_name", "path", "bad"),
    [
        ("both", ("items", 2, "disabled"), "false"),
        ("catalog", ("items", 0, "photo_count"), True),
        ("catalog", ("items", 0, "item_name"), []),
        ("both", ("items", 0, "ti_import_ref"), 9),
        ("projection", ("items", 1, "has_batch_no"), "false"),
        ("projection", ("warehouses", 0, "direct"), 0),
        ("projection", ("bins", 0, "actual_qty"), False),
        ("projection", ("files", 0, "file_url"), 7),
    ],
)
def test_snapshot_rejects_malformed_source_types(
    seed_inputs, input_name, path, bad, capfd
):
    args, out, _, _, projection, catalog, _ = seed_inputs
    paths = (
        [catalog, projection]
        if input_name == "both"
        else [catalog if input_name == "catalog" else projection]
    )
    for source_path in paths:
        data = json.loads(source_path.read_bytes())
        node = data
        for key in path[:-1]:
            node = node[key]
        node[path[-1]] = bad
        put(source_path, data)
    assert cli.main(args) == 1
    assert json.loads(capfd.readouterr().out)["error"]["code"] == "INVALID_INPUT"
    assert not out.exists()


@pytest.mark.parametrize(
    ("direct", "split", "valid"),
    [(0, False, True), (1, False, True), (1, True, True), (1, True, False)],
)
def test_snapshot_keeps_shelf_stock_in_its_parent_room_target(
    seed_inputs, direct, split, valid, capfd
):
    args, out, root, _, projection, catalog, _ = seed_inputs
    data = json.loads(catalog.read_bytes())
    data["items"][0]["balances"] = [
        {"warehouse": "TEMPLE/A/SHELF", "qty": 3 - direct},
    ]
    if direct:
        data["items"][0]["balances"].append({"warehouse": "A", "qty": direct})
    put(catalog, data)
    data = json.loads(projection.read_bytes())
    data["warehouses"].append(
        {
            "name": "SHELF",
            "label": "SHELF",
            "kind": "shelf",
            "parent": "A",
            "direct": False,
        }
    )
    rows = data["initial_count"]["rooms"]
    rows["A-DIRECT"]["balances"] = (
        [{"item_code": "COUNT", "qty": direct, "batch_no": None}] if direct else []
    )
    rows["SHELF"] = {
        "balances": [{"item_code": "COUNT", "qty": 3 - direct, "batch_no": None}]
    }
    data["bins"][0]["actual_qty"] = direct
    data["bins"].append(
        {"warehouse": "SHELF", "item_code": "COUNT", "actual_qty": 3 - direct}
    )
    put(projection, data)
    reconciliation = Path(args[args.index("--reconciliation") + 1])
    data = json.loads(reconciliation.read_bytes())
    data["entries"][0]["warehouse"] = "SHELF"
    if split:
        register = root / "register/kufang-register.csv"
        rows = register_rows(register.read_bytes())
        rows[0]["线上数量(本房间)"] = str(3 - direct)
        rows[1].update(
            {
                "Item 编号": "COUNT",
                "线上数量(本房间)": str(direct if valid else 2),
                "单位(线上)": "Nos",
            }
        )
        data["entries"][0]["live_balance"] = 3 - direct
        data["entries"][1].update(
            item_code="COUNT", warehouse="A-DIRECT", live_balance=direct if valid else 2
        )
        write_register(register, rows)
    put(reconciliation, data)
    if not valid:
        assert cli.main(args) == 1
        assert (
            json.loads(capfd.readouterr().out)["error"]["code"] == "SNAPSHOT_MISMATCH"
        )
        assert not out.exists()
        return
    assert cli.main(args) == 0
    report = json.loads(capfd.readouterr().out)
    assert report["rooms"] == 3
    assert report["positivePairs"] == 2
    assert report["registerTotalsByUnit"] == {"ea": "3"}
    manifest = json.loads((out / "snapshot-manifest.private.json").read_bytes())
    part = out / manifest["parts"][0]["path"]
    plan = json.loads((part / "offline-plan.private.json").read_bytes())["plan"]
    room_id = stable("place", "uploads-warehouse:A")
    shelf_id = stable("place", "uploads-warehouse:SHELF")
    room = next(row for row in plan["rooms"] if row["roomId"] == room_id)
    expected = {shelf_id: str(3 - direct)}
    if direct:
        expected[room_id] = str(direct)
    assert {row["key"]["placeId"]: row["qty"] for row in room["targets"]} == expected
    assert {
        key["placeId"] for key in plan["observations"][0]["reviewedTargets"]
    } == expected.keys()


@pytest.mark.parametrize(
    "failure",
    ["encrypted", "local-encrypted", "declared", "actual", "total", "directory"],
)
def test_snapshot_refuses_unsafe_archives_without_output(
    seed_inputs, failure, monkeypatch, capfd
):
    args, out, _, store, _, _, _ = seed_inputs
    folder = store / "other"
    folder.mkdir()
    archive = folder / "sample.zip"
    with ZipFile(archive, "w", compression=ZIP_DEFLATED) as handle:
        handle.writestr("sample.png", b"x" * 130)
        if failure == "total":
            handle.writestr("another.png", b"x" * 130)
    data = bytearray(archive.read_bytes())
    central = data.index(b"PK\x01\x02")
    if failure == "encrypted":
        struct.pack_into("<H", data, central + 8, 1)
    elif failure == "local-encrypted":
        struct.pack_into("<H", data, 6, 1)
    elif failure == "declared":
        struct.pack_into("<I", data, central + 24, 999)
    elif failure == "actual":
        # Both headers describe a one-byte original with a valid CRC for
        # its prefix. A ZIP reader that truncates at one would accept it.
        struct.pack_into("<I", data, 22, 1)
        struct.pack_into("<I", data, central + 24, 1)
        struct.pack_into("<I", data, 14, crc32(b"x"))
        struct.pack_into("<I", data, central + 16, crc32(b"x"))
    archive.write_bytes(data)
    monkeypatch.setattr("uploads_v2.snapshot_media.MAX_BODY", 200)
    monkeypatch.setattr(
        "uploads_v2.snapshot_media.MAX_ARCHIVE_EXPANDED_BYTES", 250, raising=False
    )
    if failure == "directory":
        monkeypatch.setattr(
            "uploads_v2.snapshot_media.MAX_ARCHIVE_DIRECTORY_BYTES", 1, raising=False
        )
    if failure != "actual":

        def unopened(*_args, **_kwargs):
            pytest.fail("validate archive metadata before opening a member")

        monkeypatch.setattr(ZipFile, "open", unopened)
    assert cli.main(args) == 1
    expected = (
        "LIMIT" if failure in {"declared", "total", "directory"} else "INVALID_ARCHIVE"
    )
    assert json.loads(capfd.readouterr().out)["error"]["code"] == expected
    assert not out.exists()


@pytest.mark.parametrize("compression", [ZIP_DEFLATED, ZIP_STORED, ZIP_BZIP2])
def test_snapshot_verifies_and_loads_a_current_attachment_from_an_archive(
    seed_inputs,
    compression,
    capfd,
):
    args, out, _, store, _, catalog, _ = seed_inputs
    folder = store / "other"
    folder.mkdir()
    value = sha256(PNG).hexdigest()
    (store / "originals" / value[:2] / (value + ".png")).unlink()
    with ZipFile(folder / "sample.zip", "w", compression=compression) as handle:
        handle.writestr("media/cover.png", PNG)
    data = json.loads(catalog.read_bytes())
    [cover] = data["items"][0].pop("attachments")
    data["files"] = [{**cover, "attached_to_name": "COUNT", "is_cover": True}]
    put(catalog, data)
    assert cli.main(args) == 0
    report = json.loads(capfd.readouterr().out)
    assert report["projectedUnverifiedMediaItems"] == 0
    assert report["catalogMedia"] == 1
    assert file_sha(out / "media" / (value + ".png")) == value


@pytest.mark.parametrize("damage", ["short-declaration", "damaged-stream"])
def test_snapshot_refuses_invalid_bzip2(seed_inputs, damage, capfd):
    args, out, _, store, _, _, _ = seed_inputs
    path = store / "other" / "invalid.zip"
    path.parent.mkdir()
    with ZipFile(path, "w", compression=ZIP_BZIP2) as archive:
        archive.writestr("large.png", b"x" * (1024 * 1024))
    data = bytearray(path.read_bytes())
    if damage == "short-declaration":
        central = data.index(b"PK\x01\x02")
        struct.pack_into("<I", data, 22, 1)
        struct.pack_into("<I", data, central + 24, 1)
    else:
        data[30 + len("large.png")] ^= 0xFF
    path.write_bytes(data)
    assert cli.main(args) == 1
    assert json.loads(capfd.readouterr().out)["error"]["code"] == "INVALID_ARCHIVE"
    assert not out.exists()


def test_attachment_matching_handles_deep_alternating_path_and_rejects_mismatch():
    choices = [[i, i + 1] for i in range(1000)] + [[0, 1]]
    compare_candidates(choices)
    with pytest.raises(InputError, match="identities differ"):
        compare_candidates([*choices, [0, 1]])


@pytest.mark.parametrize("splittable", [True, False])
def test_snapshot_packs_exact_multibyte_plan_json_or_refuses_single_record(
    seed_inputs, splittable, capfd
):
    args, out, _, _, projection, catalog, _ = seed_inputs
    current = json.loads(catalog.read_bytes())
    raw = json.loads(projection.read_bytes())
    text = "字" * (MAX_BODY // (6 if splittable else 3))
    for index in range(2 if splittable else 1):
        current["items"][index]["notes"] = text
        raw["items"][index]["description"] = text
    put(catalog, current)
    put(projection, raw)
    code = cli.main(args)
    result = json.loads(capfd.readouterr().out)
    if splittable:
        assert code == 0
        manifest = json.loads((out / "snapshot-manifest.private.json").read_bytes())
        assert any("json_bytes" in part["splitReasons"] for part in manifest["parts"])
        assert result["unexplainedStockPairs"] == 0
        for part in manifest["parts"]:
            plan_file = out / part["path"] / "offline-plan.private.json"
            plan = json.loads(plan_file.read_bytes())["plan"]
            assert len(canonical(plan)) + MIN_APPLY_OVERHEAD <= MAX_BODY
    else:
        assert code == 1
        assert result["error"]["code"] == "LIMIT"
        assert "indivisible" in result["error"]["message"]
        assert not out.exists()


def test_snapshot_reports_split_for_retirement_and_for_plan_bounds(
    seed_inputs, monkeypatch, capfd
):
    args, out, _, _, _, _, _ = seed_inputs
    assert cli.main(args) == 0
    assert json.loads(capfd.readouterr().out)["parts"] == 2
    manifest = json.loads((out / "snapshot-manifest.private.json").read_bytes())
    assert manifest["parts"][1]["splitReasons"] == ["retirement_after_create"]

    monkeypatch.setattr("uploads_v2.snapshot.MAX_BASIS_ROOMS", 1)
    narrower = out.parent / "narrower"
    assert cli.main([*args[:-1], str(narrower)]) == 0
    manifest = json.loads((narrower / "snapshot-manifest.private.json").read_bytes())
    assert [part["splitReasons"] for part in manifest["parts"]] == [
        [],
        ["rooms"],
        ["rooms"],
    ]


def test_snapshot_filename_only_gallery_requires_acknowledgement(seed_inputs, capfd):
    # M5R3-01: a file name alone must not verify a stale projected gallery.
    args, out, _, _, projection, catalog, _ = seed_inputs
    projected = json.loads(projection.read_bytes())
    projected["files"].append(
        {
            **projected["files"][0],
            "attached_to_field": None,
            "file_name": "gallery.png",
            "file_url": "/private/gallery.png",
            "content_hash": md5(
                PNG + b"synthetic Original", usedforsecurity=False
            ).hexdigest(),
        }
    )
    put(projection, projected)
    data = json.loads(catalog.read_bytes())
    row = data["items"][0]
    row["photo_count"] = 2
    row["attachments"].append({"file_name": "gallery.png"})
    put(catalog, data)
    assert cli.main(args) == 1
    assert json.loads(capfd.readouterr().out)["error"]["code"] == "PROJECTED_MEDIA"
    assert not out.exists()
    assert cli.main([*args, "--accept-projected-media"]) == 0
    report = json.loads(capfd.readouterr().out)
    assert report["projectedUnverifiedMediaItems"] == 1
