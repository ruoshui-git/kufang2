import hashlib
import shutil
import zipfile
from decimal import Decimal
from io import BytesIO
from urllib.error import HTTPError

import pytest
from conftest import (
    basis,
    item,
    place,
    put,
    room,
    snapshot,
    target,
    uid,
    write_register,
)

from uploads_v2.basis import Selection, fetch_basis
from uploads_v2.client import APIError, IntakeClient
from uploads_v2.model import (
    MAX_BODY,
    InputError,
    canonical,
    instant,
    quantity,
    review_digest,
    stable,
)
from uploads_v2.planner import plan_batch
from uploads_v2.source import load_inputs, tree_hash


@pytest.mark.parametrize(
    ("room_count", "response_limit", "call_sizes"),
    [(45, 32, [22, 23]), (8, 4, [8, 4, 4])],
)
def test_fetches_complete_room_basis_across_bounded_reads(
    room_count, response_limit, call_sizes
):
    room_ids = {uid(index) for index in range(1, room_count + 1)}
    item_id = uid(100)
    calls = []

    class Client:
        def basis(self, selection):
            calls.append(selection)
            if len(selection["roomIds"]) > response_limit:
                raise APIError(413, "LIMIT")
            return basis(
                rooms=[room(identifier) for identifier in selection["roomIds"]],
                catalog=[item(row["id"], "SYNTH-X") for row in selection["catalog"]],
            )

    result = fetch_basis(
        Selection(rooms=room_ids, catalog={("item", "id", item_id)}), Client(), None
    )

    assert result.rooms.keys() == room_ids
    assert list(result.catalog) == [("item", item_id)]
    assert [len(call["roomIds"]) for call in calls] == call_sizes
    assert calls[-1]["catalog"] == []


@pytest.mark.parametrize("outcome", ["split", "single", "hidden", "duplicate"])
def test_splits_only_oversized_basis_and_requires_exact_identities(
    monkeypatch, outcome
):
    calls = []
    # More than 16 MiB only as a combined response, with real UTF-8 byte counts.
    large = "字" * 5600
    count = {"split": 1000, "single": 1, "hidden": 2, "duplicate": 2}[outcome]
    selectors = {("item", "id", uid(index)) for index in range(1, count + 1)}

    class Response(BytesIO):
        status = 200
        headers = {}

    def open_(request, **_):
        from json import loads

        ids = [row["id"] for row in loads(request.data)["catalog"]]
        calls.append(ids)
        if outcome == "hidden" and len(calls) == 3:
            raise HTTPError(
                request.full_url,
                404,
                "",
                {},
                BytesIO(b'{"error":{"code":"NOT_FOUND"}}'),
            )
        if outcome == "single" or (outcome in ("hidden", "duplicate") and len(ids) > 1):
            return Response(b" " * (MAX_BODY + 1))
        rows = [item(value, f"SYNTH-{value[-12:].upper()}") for value in ids]
        for row in rows:
            row["values"]["description"] = large
        if outcome == "duplicate" and len(calls) == 3:
            rows[0]["id"] = calls[1][0]
        return Response(canonical({"data": basis(catalog=rows)}))

    client = IntakeClient("http://127.0.0.1", "a" * 43)
    monkeypatch.setattr(client._opener, "open", open_)
    selection = Selection(catalog=selectors)
    if outcome == "split":
        result = fetch_basis(selection, client, None)
        expected = sorted(value for _, _, value in selectors)
        assert list(result.catalog) == [("item", value) for value in expected]
        assert calls == [expected, expected[:500], expected[500:]]
    else:
        with pytest.raises(APIError if outcome == "hidden" else InputError) as exc:
            fetch_basis(selection, client, None)
        assert (
            exc.value.code
            == {"single": "LIMIT", "hidden": "NOT_FOUND", "duplicate": "MISSING_BASIS"}[
                outcome
            ]
        )
        assert len(calls) == (1 if outcome == "single" else 3)


def load(batch, *, photos=False):
    return load_inputs(
        batch.root, batch.register, batch.mapping, batch.photo_store if photos else None
    )


def test_plan_new_room_product_and_shared_capture_observations(batch):
    batch.review["places"]["T/A"] = {
        "kind": "room",
        "parent": "T",
        "sourceKey": "ROOM-A",
        "label": "样本房间",
    }
    batch.review["categories"] = {"器具": {"sourceKey": "SYNTH-CAT"}}
    batch.fixture("categories", [{"name": "器具"}])
    batch.fixture(
        "new_items",
        [
            {
                "seed_key": "SYNTH-X",
                "candidate_code": "N01",
                "item_name": "样品 1.5 L",
                "item_group": "器具",
                "stock_uom": "Pound",
                "source_capture_entry_ids": ["OBS-A", "OBS-B"],
            },
            {
                "seed_key": "SYNTH-Y",
                "candidate_code": "N02",
                "item_name": "样品 2 L",
                "item_group": "器具",
            },
        ],
    )
    batch.fixture(
        "stock_targets",
        [
            {
                "item_seed_key": "SYNTH-X",
                "warehouse": "A",
                "stock_uom": "Pound",
                "target_quantity": "3.250000",
                "source_capture_entry_ids": ["OBS-B", "OBS-A"],
            }
        ],
    )
    put(
        batch.package / "source/source_to_item_mapping.json",
        {
            "entries": [
                {"entry_id": key, "item_ref": "SYNTH-X"} for key in ("OBS-A", "OBS-B")
            ]
        },
    )
    put(
        batch.package / "source/capture/store/collections.json",
        [{"collection_id": "COL-1", "name": "合成集合", "warehouse": "A"}],
    )
    put(
        batch.package / "source/capture/store/entries.json",
        [
            {
                "entry_id": "OBS-A",
                "collection_id": "COL-1",
                "title": "样本一",
                "quantity": "约3",
                "updated_at": "rev-a",
                "observed_at": "2026-11-12T12:00:00-05:00",
            },
            {
                "entry_id": "OBS-B",
                "collection_id": "COL-1",
                "title": "样本二",
                "quantity": "未知",
            },
        ],
    )
    batch.save()
    first = plan_batch(
        load(batch), 1, None, None, basis(catalog=[place(uid(1), "T", "temple")])
    )
    plan = first["plan"]
    assert first["reviewDigest"] == review_digest(plan)
    assert plan["source"]["approvedBatchAt"] == "2026-11-12T21:30:02.000000Z"
    created = {
        c["id"]: c["values"] for c in plan["catalog"] if c["operation"] == "create"
    }
    assert created[stable("item", "SYNTH-X")]["name"] == "样品 1.5 L"
    assert created[stable("item", "SYNTH-Y")]["name"] == "样品 2 L"
    assert created[stable("item", "SYNTH-X")]["categoryId"] == stable(
        "category", "SYNTH-CAT"
    )
    assert len(plan["rooms"][0]["targets"]) == 1
    assert plan["rooms"][0] == {
        "roomId": stable("place", "ROOM-A"),
        "expectedRevision": 0,
        "previousOpeningEventId": None,
        "action": "replace",
        "targets": [
            target(stable("place", "ROOM-A"), stable("item", "SYNTH-X"), "3.25")
        ],
    }
    assert {row["sourceText"]["quantity"] for row in plan["observations"]} == {
        "约3",
        "未知",
    }
    assert {row["id"] for row in plan["observations"]} == {
        stable("observation", "COL-1", "OBS-A"),
        stable("observation", "COL-1", "OBS-B"),
    }
    assert all(
        row["reviewedTargets"] == [plan["rooms"][0]["targets"][0]["key"]]
        for row in plan["observations"]
    )
    assert (
        plan_batch(
            load(batch), 1, None, None, basis(catalog=[place(uid(1), "T", "temple")])
        )
        == first
    )


def base_catalog():
    return [
        place(uid(2), "A", parent=uid(1)),
        place(uid(3), "B", parent=uid(1)),
        item(uid(12), "SYNTH-X"),
        item(uid(13), "SYNTH-Y", "lb"),
        item(uid(14), "SYNTH-RETIRED"),
    ]


def test_legacy_projection_moves_counts_corrections_targets_then_removals(batch):
    del batch.config["stock_mode"]
    batch.review["legacyProjection"] = True
    batch.review["items"]["LEGACY-SEED"] = {"id": uid(14), "code": "SYNTH-RETIRED"}
    batch.fixture(
        "reuse_existing_items",
        [{"old_seed_key": "SYNTH-Y", "verified_production_item_code": "SYNTH-Y"}],
    )
    batch.fixture(
        "stock_targets",
        [
            {
                "old_seed_key": "SYNTH-Y",
                "warehouse": "A",
                "stock_uom": "Pound",
                "target_quantity": Decimal("0.100001").to_eng_string(),
            }
        ],
    )
    batch.extra(
        "movements_file",
        {
            "posting_date": "2026-11-12",
            "posting_time": "01:02:03",
            "transfers": [
                {
                    "doc": "move-demo",
                    "rows": [
                        {
                            "item_code": "SYNTH-X",
                            "from": "A",
                            "to": "B",
                            "qty": 2,
                            "from_before": 7,
                        }
                    ],
                }
            ],
            "count_adjustments": [
                {
                    "doc": "recount-demo",
                    "warehouse": "B",
                    "rows": [{"item_code": "SYNTH-X", "before": 2, "after": 3}],
                }
            ],
        },
    )
    batch.extra(
        "opening_corrections_file",
        {
            "corrections": [
                {
                    "warehouse": "B",
                    "doctype": "Stock Reconciliation",
                    "doc": "corr-demo",
                    "expected_rows": {"SYNTH-X": 3},
                    "amended_rows": {"SYNTH-X": 3},
                },
            ]
        },
    )
    batch.extra(
        "existing_item_updates_file",
        {
            "SYNTH-RETIRED": {
                "ti_import_ref": "LEGACY-SEED",
                "from": {"disabled": False},
                "to": {"disabled": True},
            }
        },
    )
    batch.save()
    state = basis(
        [
            room(uid(2), target(uid(2), uid(12), "7")),
            room(
                uid(3),
                target(uid(3), uid(14), "4"),
                target(uid(3), uid(13), "0.200002", condition="damaged"),
            ),
        ],
        base_catalog(),
    )
    result = plan_batch(load(batch), 2, None, None, state)
    plan = result["plan"]
    assert plan["rooms"][0]["targets"] == [
        target(uid(2), uid(12), "5"),
        target(uid(2), uid(13), "0.100001"),
    ]
    assert plan["rooms"][1]["targets"] == [
        target(uid(3), uid(12), "3"),
        target(uid(3), uid(13), "0.200002", condition="damaged"),
    ]
    assert any(
        row["id"] == uid(14) and row["values"] == {"retired": True}
        for row in plan["catalog"]
    )
    assert plan["rooms"][1]["previousOpeningEventId"] == "15"
    retained = {row["path"] for row in result["inputHashes"]}
    assert {
        "batch/movements_file.json",
        "batch/opening_corrections_file.json",
    } <= retained


def test_zero_after_issue_and_explicit_empty_event(batch):
    lot_id = uid(20)
    batch.review["lots"] = {"LOT-A": {"id": lot_id}}
    batch.review["emptyRooms"] = ["B"]
    batch.extra(
        "movements_file",
        {
            "count_adjustments": [
                {
                    "doc": "issue-demo",
                    "warehouse": "A",
                    "kind": "issue",
                    "rows": [
                        {
                            "item_code": "SYNTH-X",
                            "before": 2,
                            "after": 0,
                            "batches": [{"batch_id": "LOT-A", "qty": 2}],
                        }
                    ],
                }
            ]
        },
    )
    batch.save()
    catalog = [
        place(uid(2), "A", parent=uid(1)),
        place(uid(3), "B", parent=uid(1)),
        item(uid(12), "SYNTH-X", tracking="lot"),
        {
            "entity": "lot",
            "id": lot_id,
            "version": 1,
            "values": {"itemId": uid(12), "code": "LOT-A"},
        },
    ]
    rooms = [room(uid(2), target(uid(2), uid(12), "2", lot=lot_id)), room(uid(3))]
    plan = plan_batch(load(batch), 1, None, None, basis(rooms, catalog))["plan"]
    assert [(row["action"], row["targets"]) for row in plan["rooms"]] == [
        ("replace", []),
        ("replace", []),
    ]
    assert any(
        row["id"] == lot_id and row["operation"] == "verify" for row in plan["catalog"]
    )


def test_month_expiry_and_unknown_exact_lot_allocation(batch):
    batch.fixture(
        "new_items",
        [{"seed_key": "SYNTH-X", "item_name": "示例", "has_expiry_date": True}],
    )
    batch.fixture(
        "stock_targets",
        [
            {
                "item_seed_key": "SYNTH-X",
                "warehouse": "A",
                "target_quantity": 3,
                "batches": [
                    {"batch_id": "M", "expiry_date": "2028-02", "quantity": 2},
                    {
                        "batch_id": "U",
                        "expiry_date": "不确定",
                        "precision": "unknown",
                        "quantity": 1,
                    },
                ],
            }
        ],
    )
    batch.save()
    plan = plan_batch(
        load(batch),
        1,
        None,
        None,
        basis([room(uid(2))], [place(uid(2), "A", parent=uid(1))]),
    )["plan"]
    lots = {
        row["values"]["code"]: row["values"]
        for row in plan["catalog"]
        if row["entity"] == "lot"
    }
    assert (lots["M"]["precision"], lots["M"]["first"], lots["M"]["last"]) == (
        "month",
        "2028-02-01",
        "2028-02-29",
    )
    assert (lots["U"]["precision"], lots["U"]["first"], lots["U"]["sourceNote"]) == (
        "unknown",
        None,
        "不确定",
    )


def test_missing_legacy_consent_and_movement_baseline_are_denied(batch):
    del batch.config["stock_mode"]
    batch.save()
    with pytest.raises(InputError, match="legacy transaction"):
        plan_batch(load(batch), 1, None, None, basis())
    batch.review["legacyProjection"] = True
    batch.extra(
        "movements_file",
        {
            "transfers": [
                {
                    "doc": "move",
                    "rows": [
                        {
                            "item_code": "SYNTH-X",
                            "from": "A",
                            "to": "B",
                            "qty": 2,
                            "from_before": 3,
                        },
                    ],
                }
            ]
        },
    )
    batch.save()
    state = basis(
        [room(uid(2), target(uid(2), uid(12), "4")), room(uid(3))], base_catalog()
    )
    with pytest.raises(InputError, match="transfer before"):
        plan_batch(load(batch), 1, None, None, state)


def test_same_serial_cannot_move_across_rooms(batch):
    asset = uid(20)
    batch.review["units"] = {"UNIT-A": {"id": asset}}
    batch.review["emptyRooms"] = ["A"]
    batch.fixture(
        "reuse_existing_items",
        [{"old_seed_key": "SYNTH-X", "verified_production_item_code": "SYNTH-X"}],
    )
    batch.fixture(
        "stock_targets",
        [
            {
                "old_seed_key": "SYNTH-X",
                "warehouse": "B",
                "target_quantity": 1,
                "units": [{"source_ref": "UNIT-A", "asset_tag": "ASSET-1"}],
            }
        ],
    )
    batch.save()
    catalog = [
        place(uid(2), "A", parent=uid(1)),
        place(uid(3), "B", parent=uid(1)),
        item(uid(12), "SYNTH-X", tracking="serial"),
        {
            "entity": "unit",
            "id": asset,
            "version": 1,
            "values": {"itemId": uid(12), "assetTag": "ASSET-1", "state": "physical"},
        },
    ]
    from_room = room(uid(2), target(uid(2), uid(12), "1", unit=asset))
    with pytest.raises(InputError, match="cross-room"):
        plan_batch(
            load(batch), 1, None, None, basis([from_room, room(uid(3))], catalog)
        )


def test_conversion_matches_original_zip_digest_and_checks_every_member(batch):
    members = snapshot(batch.package)
    record_path = batch.package.with_name("synthetic.conversion.json")
    record = {
        "zip_name": "original.zip",
        "zip_sha256": "b" * 64,
        "tree_sha256": tree_hash(members),
        "members": members,
    }
    put(record_path, record)
    batch.config.update(package="package/original.zip", package_sha256="b" * 64)
    batch.save()
    reviewed = load(batch)
    assert reviewed.package.digest == record["tree_sha256"]
    assert reviewed.manifest["batch/package/synthetic.conversion.json"] == (
        hashlib.sha256(record_path.read_bytes()).hexdigest()
    )
    (batch.package / "validate_seed.py").write_text("changed")
    with pytest.raises(InputError, match="differs from its reviewed record"):
        load(batch)


def test_legacy_zip_verified_without_extracting_or_executing(batch):
    archive = batch.package.with_name("legacy.zip")
    tree = tree_hash(snapshot(batch.package))
    with zipfile.ZipFile(archive, "w") as output:
        for path in batch.package.rglob("*"):
            if path.is_file():
                output.write(
                    path, "legacy/" + path.relative_to(batch.package).as_posix()
                )
    shutil.rmtree(batch.package)
    batch.config.update(
        package="package/legacy.zip",
        package_sha256=hashlib.sha256(archive.read_bytes()).hexdigest(),
    )
    batch.save()
    assert load(batch).package.digest == tree
    assert not batch.package.exists()
    with zipfile.ZipFile(archive, "a") as output:
        output.writestr("legacy/../escape.json", "{}")
    batch.config["package_sha256"] = hashlib.sha256(archive.read_bytes()).hexdigest()
    batch.save()
    with pytest.raises(InputError, match="normalized relative"):
        load(batch)


def test_external_media_original_and_renamed_rendition_keep_observation_id(batch):
    rendition, original = b"synthetic reviewed webp", b"synthetic Capture JPEG"
    rd, od = [hashlib.sha256(value).hexdigest() for value in (rendition, original)]
    for path, data in [
        (batch.photo_store / "media" / rd[:2] / f"{rd}.webp", rendition),
        (batch.photo_store / "originals" / od[:2] / f"{od}.jpg", original),
    ]:
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(data)
    batch.review["collections"] = {"COLLECTION": {"name": "合成集合", "location": "A"}}
    batch.review["entries"] = {
        "ENTRY": {"collection": "COLLECTION", "status": "photo-only", "item": "SYNTH-X"}
    }
    batch.review["mediaEvidence"] = {"PHOTO": [{"observation": "ENTRY"}]}
    batch.fixture(
        "new_items",
        [
            {
                "seed_key": "SYNTH-X",
                "item_name": "合成物品",
                "photos": [{"photo_id": "PHOTO", "is_cover": True}],
            }
        ],
    )
    plans = []
    for filename in ("old.webp", "renamed.webp"):
        member = f"media/{filename}"
        batch.fixture(
            "media_index",
            [
                {
                    "photo_id": "PHOTO",
                    "path": member,
                    "sha256": rd,
                    "original_capture_sha256": od,
                }
            ],
        )
        batch.save({**snapshot(batch.package), member: rd})
        plans.append(
            plan_batch(
                load(batch, photos=True),
                1,
                None,
                None,
                basis(catalog=[place(uid(2), "A", parent=uid(1))]),
            )
        )
    first, new = plans
    assert (
        first["plan"]["observations"][0]["id"] == new["plan"]["observations"][0]["id"]
    )
    assert first["reviewDigest"] != new["reviewDigest"]
    assert set(new["evidenceFiles"]) == {rd, od}
    assert {row["digest"] for row in new["plan"]["evidenceLinks"]} == {rd, od}
    assert new["plan"]["media"][0]["expectedCoverDigest"] is None
    (batch.photo_store / "media" / rd[:2] / f"{rd}.webp").write_bytes(b"tampered")
    with pytest.raises(InputError, match="hash mismatch"):
        load(batch, photos=True)


@pytest.mark.parametrize(
    "bad", ["1e0", ".5", "0.0000001", "1000000000000000", "-1", float("nan"), True]
)
def test_invalid_quantity_does_not_get_rounded(bad):
    with pytest.raises(InputError):
        quantity(bad)


def test_iso_and_canonical_sorting():
    assert instant("2026-11-01T01:30:00-04:00") == "2026-11-01T05:30:00.000000Z"
    with pytest.raises(InputError):
        instant("2026-11-01T01:30:00-00:00")
    assert canonical({"\uffff": 2, "\U00010000": 1}) == '{"𐀀":1,"￿":2}'.encode()


def test_spring_gap_wrong_explicit_offset_is_denied(batch):
    batch.config.update(posting_date="2026-03-08", posting_time="02:30:00")
    batch.save()
    with pytest.raises(InputError, match="does not exist"):
        load(batch).approved_at()


def test_register_original_text_and_skip_reason(batch):
    write_register(
        batch.register,
        [
            {
                "房间": "A",
                "Capture 分组": "集合",
                "原始标题": "合成",
                "原始数量": "几件",
                "状态": "excluded_duplicate",
                "批次": "synthetic-batch",
                "entry_id": "E",
                "排除原因": "重复录入",
                "Capture 更新时间": "rev1",
            }
        ],
    )
    batch.review["entries"] = {"E": {"collection": "C"}}
    batch.save()
    plan = plan_batch(
        load(batch),
        1,
        "part-a",
        None,
        basis(catalog=[place(uid(2), "A", parent=uid(1))]),
    )["plan"]
    assert (plan["source"]["partRef"], plan["planId"]) == (
        "part-a",
        stable("plan", "synthetic-batch", "part-a"),
    )
    assert plan["observations"][0]["sourceText"]["quantity"] == "几件"
    assert plan["skips"] == [
        {"rowId": stable("observation", "C", "E"), "reason": "重复录入"}
    ]


def test_exact_same_room_serial_relocation_preserves_other_shelf_stock(batch):
    unit_id = uid(20)
    shelf = uid(21)
    batch.review["places"]["T/A/S"] = {"kind": "shelf", "room": "T/A", "id": shelf}
    batch.review["locations"]["A-SHELF"] = "T/A/S"
    batch.review["units"] = {"UNIT-A": {"id": unit_id}}
    batch.fixture(
        "reuse_existing_items",
        [{"old_seed_key": "SYNTH-X", "verified_production_item_code": "SYNTH-X"}],
    )
    batch.fixture(
        "stock_targets",
        [
            {
                "old_seed_key": "SYNTH-X",
                "warehouse": "A-SHELF",
                "target_quantity": 1,
                "units": [
                    {"source_ref": "UNIT-A", "asset_tag": "ASSET-1", "from": "A"}
                ],
            }
        ],
    )
    batch.save()
    catalog = [
        place(uid(2), "A", parent=uid(1)),
        place(shelf, "S", "shelf", uid(2)),
        item(uid(12), "SYNTH-X", tracking="serial"),
        item(uid(13), "SYNTH-Y"),
        {
            "entity": "unit",
            "id": unit_id,
            "version": 1,
            "values": {"itemId": uid(12), "assetTag": "ASSET-1", "state": "physical"},
        },
    ]
    prior = room(
        uid(2), target(uid(2), uid(12), "1", unit=unit_id), target(shelf, uid(13), "2")
    )
    bundle = plan_batch(load(batch), 1, None, None, basis([prior], catalog))
    assert bundle["plan"]["rooms"][0]["targets"] == [
        target(shelf, uid(12), "1", unit=unit_id),
        target(shelf, uid(13), "2"),
    ]
    assert bundle["roomBasis"] == [{"roomId": uid(2), "targets": prior["targets"]}]


def test_review_resolution_is_digest_bound_and_uses_matching_verify(batch):
    entry = stable("observation", "C", "E")
    collection = stable("collection", "C")
    batch.review["collections"] = {"C": {"name": "合成", "location": "A"}}
    reviewed = {
        "collection": "C",
        "existing": True,
        "status": "imported",
        "item": "SYNTH-X",
        "resolveReview": True,
    }
    batch.review["entries"] = {"E": reviewed}
    batch.review["verifyRooms"] = ["A"]
    batch.save()
    current = target(uid(2), uid(12), "2")
    snapshot = basis(
        [room(uid(2), current)],
        [place(uid(2), "A", parent=uid(1)), item(uid(12), "SYNTH-X")],
        [{"id": collection, "sourceRevision": "C1", "revision": 1}],
        [{"id": entry, "sourceRevision": "E1", "revision": 2}],
    )
    bundle = plan_batch(load(batch), 1, None, None, snapshot)
    plan = bundle["plan"]
    observation = plan["observations"][0]
    assert observation["resolveReview"] is True
    assert observation["expectedRevision"] == 2
    assert observation["reviewedTargets"] == [current["key"]]
    assert plan["rooms"][0]["action"] == "verify"
    omitted = {
        **plan,
        "observations": [
            {k: v for k, v in observation.items() if k != "resolveReview"}
        ],
    }
    explicit_false = {**plan, "observations": [{**observation, "resolveReview": False}]}
    assert review_digest(omitted) == review_digest(explicit_false)
    assert review_digest(explicit_false) != bundle["reviewDigest"]
    del batch.review["verifyRooms"]
    batch.save()
    with pytest.raises(InputError, match="matching whole-room command"):
        plan_batch(load(batch), 1, None, None, snapshot)


def test_online_basis_rereads_discovered_items_and_rechecks_latest_stock(batch):
    batch.review["verifyRooms"] = ["A"]
    batch.save()
    baseline_item = item(uid(12), "SYNTH-X")
    known_room = place(uid(2), "A", parent=uid(1))

    class ReadOnlyBasis:
        def __init__(self, change):
            self.calls = []
            self.change = change

        def basis(self, selector):
            self.calls.append(selector)
            metadata = [known_room]
            current = room(uid(2), target(uid(2), uid(12), "1"))
            if len(self.calls) > 1:
                metadata.append(baseline_item)
                new_item = uid(23) if self.change else uid(12)
                current = room(uid(2), target(uid(2), new_item, "2"), revision=7)
            return basis([current], metadata)

    client = ReadOnlyBasis(change=False)
    result = plan_batch(load(batch), 1, None, client)
    assert len(client.calls) == 2
    assert {"entity": "item", "id": uid(12)} in client.calls[1]["catalog"]
    planned = result["plan"]["rooms"][0]
    assert planned["expectedRevision"] == 7
    assert planned["targets"] == [target(uid(2), uid(12), "2")]
    with pytest.raises(InputError, match="missing guarded catalog"):
        plan_batch(load(batch), 1, None, ReadOnlyBasis(change=True))


def test_prep_capture_selector_and_deferral_are_preserved(batch):
    put(
        batch.root / "prep.json",
        {
            "collections": {"id:COL": {"warehouse": "B"}},
            "deferred_collections": [{"id": "COL", "reason": "尚未确认"}],
        },
    )
    put(
        batch.package / "source/capture/store/collections.json",
        [{"collection_id": "COL", "name": "合成"}],
    )
    put(
        batch.package / "source/capture/store/entries.json",
        [
            {"entry_id": "OBS", "collection_id": "COL", "title": "示例"},
        ],
    )
    batch.review["entries"] = {"OBS": {"collection": "COL"}}
    batch.save()
    plan = plan_batch(load(batch), 1, None, None, basis(catalog=base_catalog()))["plan"]
    assert plan["collections"][0]["deferredReason"] == "尚未确认"
    assert plan["collections"][0]["placeId"] == uid(3)
    assert plan["observations"][0]["status"] == "deferred"
    assert plan["skips"] == [
        {"rowId": stable("observation", "COL", "OBS"), "reason": "尚未确认"}
    ]


def test_reviewed_skip_without_place_is_bound_to_the_plan(batch):
    skip = {"rowId": uid(950), "reason": "No current room in reviewed source"}
    batch.review["reviewedSkips"] = [skip]
    batch.save()
    snapshot = basis(catalog=base_catalog())

    result = plan_batch(load(batch), 1, None, None, snapshot)
    assert result["plan"]["skips"] == [skip]
    assert result["plan"]["observations"] == []
    assert result["reviewDigest"] != review_digest({**result["plan"], "skips": []})

    batch.review["reviewedSkips"] = [skip, skip]
    batch.save()
    with pytest.raises(InputError, match="duplicate identity"):
        plan_batch(load(batch), 1, None, None, snapshot)
