from copy import deepcopy

import pytest
from conftest import put, uid

from uploads_v2.cli import parser, run
from uploads_v2.client import accepted_result, make_request, plan_bundle, preview_bundle
from uploads_v2.model import InputError, canonical, review_digest, sha
from uploads_v2.transaction import normalize_transaction


def transaction():
    item, source, target = uid(1), uid(2), uid(3)
    return {
        "schemaVersion": 2,
        "planId": uid(8),
        "version": 1,
        "mode": "transaction",
        "source": {
            "system": "kufang-uploads",
            "batchRef": "example",
            "partRef": "live",
            "packageDigest": "a" * 64,
            "batchDigest": "b" * 64,
        },
        "roomBasis": [{"roomId": source, "expectedRevision": 5}],
        "placeBasis": [
            {"placeId": target, "roomId": source, "expectedRevision": 1},
            {"placeId": source, "roomId": source, "expectedRevision": 5},
        ],
        "operations": [
            {
                "id": uid(12),
                "kind": "transfer",
                "input": {
                    "lines": [
                        {
                            "from": source,
                            "to": target,
                            "itemId": item,
                            "entryUnit": "ea",
                            "condition": "fit",
                            "qty": "1.0",
                            "allocations": [{"qty": "1.000"}],
                        }
                    ],
                },
            },
            {
                "id": uid(11),
                "kind": "recount",
                "input": {
                    "placeIds": [target, source],
                    "observedAt": "2026-10-15T12:00:00-04:00",
                    "observations": [
                        {
                            "key": {
                                "placeId": target,
                                "itemId": item,
                                "condition": "fit",
                            },
                            "qty": "1",
                        }
                    ],
                },
            },
        ],
        **{
            key: []
            for key in (
                "catalog",
                "collections",
                "observations",
                "skips",
                "evidence",
                "evidenceLinks",
                "media",
            )
        },
    }


class Preview:
    def preview(self, plan):
        rows = []
        for op in plan["operations"]:
            review = {
                "scope": plan["placeBasis"],
                "time": {"effectiveAt": None, "explicitBackdate": False},
                "before": {"holdings": [], "damageSources": [], "countRows": []},
                "effects": {"legs": [], "countBoundary": [], "expiredLotIds": []},
            }
            value = sha(
                canonical(
                    {**{key: op[key] for key in ("id", "kind", "input")}, **review}
                )
            )
            rows.append({"id": op["id"], "basisDigest": value, "review": review})
        return {
            "operations": rows,
            "skips": plan["skips"],
            "findings": [],
            "reviewDigest": review_digest(plan)
            if all(op["basisDigest"] for op in plan["operations"])
            else None,
        }


def test_explicit_live_plan_then_second_preview_and_approval(tmp_path):
    plan = transaction()
    basis = {
        "roomBasis": [{**row, "phase": "live"} for row in plan.pop("roomBasis")],
        "placeBasis": plan.pop("placeBasis"),
    }
    basis_file = tmp_path / "basis.json"
    input_file = tmp_path / "input.json"
    put(basis_file, {"data": basis})
    put(input_file, {"plan": plan, "evidenceFiles": {}})
    args = parser().parse_args(
        [
            "plan-transaction",
            "--input-file",
            str(input_file),
            "--basis-file",
            str(basis_file),
        ]
    )
    bundle, status = run(args, Preview(), "")
    approved, review = plan_bundle(bundle)
    assert status == 0
    assert [row["id"] for row in approved["operations"]] == [uid(12), uid(11)]
    assert approved["operations"][0]["input"]["lines"][0]["allocations"] == [
        {"qty": "1", "lotId": None, "unitId": None, "damageFrom": []}
    ]
    assert (
        approved["operations"][1]["input"]["observedAt"]
        == "2026-10-15T16:00:00.000000Z"
    )
    assert approved["placeBasis"][0]["placeId"] == uid(2)
    artifact = canonical(
        {
            "reviewDigest": review,
            "approvedAt": "2026-10-15T16:00:00Z",
            "reference": "Synthetic live review",
        }
    )
    preview = preview_bundle(Preview(), bundle)
    request = make_request(bundle, preview, artifact)
    assert request["apply"]["plan"] == approved
    assert request["apply"]["approval"]["reviewDigest"] == review
    preview["data"]["operations"][0]["review"]["effects"]["legs"] = [{"delta": "2"}]
    with pytest.raises(InputError, match="differs from the reviewed"):
        make_request(bundle, preview, artifact)


def test_live_reconciliation_checks_order_native_count_identity_and_touched_scope(
    tmp_path,
):
    plan = normalize_transaction(transaction())
    for op, result in zip(
        plan["operations"], Preview().preview(plan)["operations"], strict=True
    ):
        op["basisDigest"] = result["basisDigest"]
    bundle = {"plan": plan, "reviewDigest": review_digest(plan)}
    result = {
        "planId": plan["planId"],
        "version": plan["version"],
        "reviewDigest": bundle["reviewDigest"],
        "catalog": [],
        "observations": [],
        "media": [],
        "skips": [],
        "operations": [
            {
                "id": op["id"],
                "kind": op["kind"],
                "basisDigest": op["basisDigest"],
                "eventId": str(i),
                "placeIds": [uid(2), uid(3)],
                "countId": op["id"] if op["kind"] == "recount" else None,
                "effectiveAt": "2026-10-15T16:00:00.000000Z",
            }
            for i, op in enumerate(plan["operations"], 1)
        ],
    }
    plan_file = tmp_path / "reviewed.json"
    result_file = tmp_path / "result.json"
    put(plan_file, bundle)
    put(result_file, {"data": result})
    args = parser().parse_args(
        [
            "reconcile-transaction",
            "--plan-file",
            str(plan_file),
            "--accepted",
            str(result_file),
        ]
    )
    summary, status = run(args, None, "")
    assert status == 0 and summary["matched"]
    assert summary["placeIds"] == [uid(2), uid(3)] and summary["roomIds"] == [uid(2)]
    for field, bad_value in (
        ("placeIds", [uid(2)]),
        ("countId", None),
        ("basisDigest", "9" * 64),
    ):
        changed = deepcopy(result)
        changed["operations"][1][field] = bad_value
        with pytest.raises(InputError, match="lineage differ"):
            accepted_result(changed, plan, bundle["reviewDigest"])


def test_no_implicit_conversion_and_reject_invalid_live_basis():
    plan = transaction()
    plan["mode"] = "commissioning"
    with pytest.raises(InputError, match="explicit schemaVersion"):
        normalize_transaction(plan)
    plan["mode"] = "transaction"
    plan["placeBasis"].pop()
    with pytest.raises(InputError, match="exact room and place"):
        normalize_transaction(plan)
