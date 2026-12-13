"""Run with a fresh disposable stack.

KUFANG_STACK=kufang2-m8-uploads-rehearsal P3A_HTTP_PORT=8350 \
    KUFANG_GATE_MIN_AVAILABLE_MIB=1536 KUFANG_P3A_TEST_HOOKS=0 kufang/run up
P3A_HTTP_PORT=8350 KUFANG_M8_UPLOADS_REHEARSAL=1 uv run --locked --project tools/uploads-v2 pytest -q -s \
    tools/uploads-v2/tests/test_m8_rehearsal.py
KUFANG_STACK=kufang2-m8-uploads-rehearsal P3A_HTTP_PORT=8350 kufang/run down
"""

import json
import os
import secrets
import subprocess
from datetime import UTC, datetime, timedelta
from hashlib import sha256
from http.client import HTTPConnection
from pathlib import Path
from uuid import uuid4

import pytest
from conftest import put, write_register
from test_m8_categories import LEAF, TOP_LEVEL, category_id, read_json, reshape_taxonomy
from test_snapshot import PNG, build_seed_inputs

from uploads_v2 import cli
from uploads_v2.model import stable

STACK = "kufang2-m8-uploads-rehearsal"
PORT = os.getenv("P3A_HTTP_PORT", "8350")
BASE_URL = f"http://127.0.0.1:{PORT}"
REPO = Path(__file__).resolve().parents[3]
REPLAY_TABLES = (
    "category",
    "item",
    "item_code",
    "place",
    "lot",
    "lot_revision",
    "holding",
    "event",
    "event_line",
    "event_place",
    "stock_delta",
    "opening_revision",
    "intake_plan",
    "intake_plan_version",
    "intake_plan_approval",
    "intake_opening",
    "intake_opening_observation",
    "intake_collection",
    "intake_collection_revision",
    "intake_observation",
    "intake_observation_revision",
    "intake_evidence_link",
    "intake_media",
    "attachment",
    "blob",
    "staged_upload",
    "audit",
    "request_receipt",
    "outbox",
    "outbox_effect",
)


def operator(action, *args, stdin=None):
    return subprocess.run(
        [str(REPO / "kufang/run"), action, *args, "--reason", "Synthetic M8 rehearsal"],
        env={
            **os.environ,
            "KUFANG_STACK": STACK,
            "P3A_HTTP_PORT": PORT,
            "P3B_PROFILE": "dev",
            "KUFANG_P3A_TEST_HOOKS": "0",
        },
        input=stdin,
        text=True,
        capture_output=True,
        check=True,
        timeout=30,
    ).stdout.strip()


def sql(query):
    return subprocess.run(
        [
            "docker",
            "exec",
            f"{STACK}-disposable-db-1",
            "sh",
            "-ec",
            'export PGPASSWORD="$POSTGRES_PASSWORD"; '
            'export PGOPTIONS="-c default_transaction_read_only=on -c search_path=kufang,public"; '
            'exec psql -XwAtq -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d kufang -c "$1"',
            "psql",
            query,
        ],
        text=True,
        capture_output=True,
        check=True,
        timeout=30,
    ).stdout.strip()


def rows(columns, source):
    return [
        tuple(json.loads(line))
        for line in sql(
            f"SELECT jsonb_build_array({columns}) FROM {source}"
        ).splitlines()
    ]


def replay_state():
    # Including xmin detects updates that re-save identical values.
    scans = [
        f"""SELECT '{table}', count(*),
            md5(coalesce(string_agg(snapshot, E'\n' ORDER BY snapshot), ''))
            FROM (SELECT to_jsonb(t)::text || '/' || xmin::text AS snapshot FROM {table} t) tuples"""
        for table in REPLAY_TABLES
    ]
    return sql(" UNION ALL ".join(scans) + " ORDER BY 1")


def cli_json(capsys, *args, out=None):
    output_args = [] if out is None else ["--out", str(out)]
    status = cli.main([*map(str, args), *output_args])
    stdout = capsys.readouterr().out
    result = json.loads(stdout) if out is None else read_json(out)
    assert status == 0, result.get("error")
    return result


def configure_units(password):
    http = HTTPConnection("127.0.0.1", int(PORT), timeout=10)
    headers = {
        "Accept": "application/json",
        "Content-Type": "application/json",
        "Origin": BASE_URL,
    }
    try:
        http.request(
            "POST",
            "/api/v1/session",
            json.dumps({"login": "m8-rehearsal", "password": password}),
            headers,
        )
        response = http.getresponse()
        body = json.loads(response.read())
        assert response.status == 200, body.get("error")
        headers["Cookie"] = response.getheader("Set-Cookie").split(";", 1)[0]
        headers["X-CSRF-Token"] = body["data"]["csrfToken"]
        for code, label, scale in (("ea", "Each", 0), ("lb", "Pound", 6)):
            unit = {
                "code": code,
                "label": label,
                "scale": scale,
                "categoryCode": "legacy",
            }
            http.request(
                "POST",
                "/api/v1/catalog/units",
                json.dumps(unit),
                {**headers, "Idempotency-Key": str(uuid4())},
            )
            response = http.getresponse()
            data = json.loads(response.read())
            assert response.status == 201, data.get("error")
            assert data["data"]["code"] == code
    finally:
        http.close()


def complete_capture_fixture(root):
    recon_path = root / "reconciliation/reconcile.json"
    recon = read_json(recon_path)
    recon["no_capture_source"] = []
    recon["entries"][1].update(
        status="imported", item_code="WEIGHT", warehouse="B", live_balance="1.25"
    )
    put(recon_path, recon)
    write_register(
        root / "register/kufang-register.csv",
        [
            {
                "entry_id": entry,
                "房间": room,
                "状态": "imported",
                "批次": "archive",
                "Item 编号": code,
                "线上数量(本房间)": quantity,
                "单位(线上)": unit,
                "原始标题": title,
            }
            for entry, room, code, quantity, unit, title in (
                ("entry-a", "A", "COUNT", "3", "Nos", "Sample A"),
                ("entry-b", "B", "WEIGHT", "1.25", "Pound", "Sample B"),
            )
        ],
    )
    for suffix, photo_ids in (("a", {"photo-a"}), ("b", set())):
        path = root / f"capture/synthetic/items/cap-{suffix}.json"
        capture = read_json(path)
        capture["photos"] = [
            photo for photo in capture["photos"] if photo["id"] in photo_ids
        ]
        put(path, capture)


@pytest.mark.skipif(
    os.getenv("KUFANG_M8_UPLOADS_REHEARSAL") != "1",
    reason="requires the fresh loopback M8 rehearsal stack",
)
def test_fresh_postgres_uploads_rehearsal(tmp_path, monkeypatch, capsys):
    assert sql("SELECT to_regnamespace('kufang_disposable') IS NOT NULL") == "t"
    empty = replay_state()
    assert all(line.split("|")[1] == "0" for line in empty.splitlines())

    seed_inputs = build_seed_inputs(tmp_path)
    args, out, root, *_ = seed_inputs
    reshape_taxonomy(seed_inputs, declare_root=True)
    complete_capture_fixture(root)
    summary = cli_json(capsys, *args)
    assert summary["rooms"] == 3 and summary["parts"] == 2
    assert summary["positivePairs"] == summary["mappedObservations"] == 2
    assert summary["totalsByUnit"] == {"ea": "3", "lb": "1.25"}
    assert summary["catalogMedia"] == 1 and summary["unexplainedStockPairs"] == 0
    assert summary["skips"] == summary["projectedUnverifiedMediaItems"] == 0

    password = secrets.token_urlsafe(24)
    actor = operator(
        "account-create",
        "--first-admin",
        "--login",
        "m8-rehearsal",
        stdin=password + "\n",
    ).splitlines()[-1]
    configure_units(password)
    token = json.loads(
        operator("intake-token-create", "--account", actor).splitlines()[-1]
    )
    monkeypatch.setenv("KUFANG_V2_BASE_URL", BASE_URL)
    monkeypatch.setenv("KUFANG_V2_TOKEN", token["token"])

    accepted = []
    requests = []
    places = {}
    entries = {}
    register = out / "register.private.csv"
    manifest = read_json(out / "snapshot-manifest.private.json")
    for part in manifest["parts"]:
        folder = out / part["path"]
        mapping = folder / "mapping.json"
        approved = folder / "approval.json"
        request = folder / "request.json"
        result = folder / "accepted.json"
        bundle = folder / "plan.json"
        preview = folder / "preview.json"
        approved_mapping = read_json(mapping)
        entries.update(approved_mapping["entries"])
        places.update(approved_mapping["places"])
        cli_json(
            capsys,
            "plan",
            "--batch",
            folder,
            "--register",
            register,
            "--mapping",
            mapping,
            "--part-ref",
            part["partRef"],
            "--version",
            part["version"],
            out=bundle,
        )
        reviewed = cli_json(capsys, "preview", "--plan-file", bundle, out=preview)
        put(
            approved,
            {
                "reviewDigest": reviewed["data"]["reviewDigest"],
                "reference": "Synthetic M8 rehearsal",
                "approvedAt": (datetime.now(UTC) - timedelta(minutes=1)).isoformat(),
            },
        )
        applied = cli_json(
            capsys,
            "apply",
            "--plan-file",
            bundle,
            "--preview-file",
            preview,
            "--approval-file",
            approved,
            "--artifact-file",
            preview,
            "--stage-evidence",
            "--request-out",
            request,
            out=result,
        )
        assert applied["meta"]["replayed"] is False
        accepted.append(result)
        requests.append((request, applied["data"]))

    room_ids = {name: stable("place", f"uploads-warehouse:{name}") for name in "ABC"}
    temple_id = stable("place", "uploads-warehouse:TEMPLE")
    item_ids = {
        code: stable("item", f"seed-{code}") for code in ("COUNT", "WEIGHT", "RETIRED")
    }
    lot_ids = {
        name: stable("lot", item_ids["WEIGHT"], f"uploads-lot:{name}")
        for name in ("LOT-A", "LOT-B")
    }
    assert rows("id, label, parent_id", 'category ORDER BY label COLLATE "C"') == [
        (category_id(LEAF), LEAF, category_id(TOP_LEVEL[0])),
        *((category_id(name), name, None) for name in TOP_LEVEL),
    ]
    assert rows(
        "id, code, name, description, category_id, base_unit, tracking, retired",
        "item JOIN item_code ON id = item_id ORDER BY code",
    ) == [
        (
            item_ids[code],
            code,
            f"Synthetic {code}",
            "Synthetic note",
            category,
            unit,
            tracking,
            retired,
        )
        for code, category, unit, tracking, retired in (
            ("COUNT", None, "ea", "none", False),
            ("RETIRED", category_id(TOP_LEVEL[2]), "ea", "none", True),
            ("WEIGHT", category_id(LEAF), "lb", "lot", False),
        )
    ]
    assert rows(
        "id, label, kind, parent_id, room_id, phase, storable",
        'place ORDER BY label COLLATE "C"',
    ) == [
        *(
            (identifier, name, "room", temple_id, identifier, "commissioning", True)
            for name, identifier in room_ids.items()
        ),
        (temple_id, "TEMPLE", "temple", None, None, None, False),
    ]
    assert rows(
        "room_id, previous_event_id, event_id IS NOT NULL",
        "intake_opening ORDER BY room_id",
    ) == [(identifier, None, True) for identifier in sorted(room_ids.values())]
    assert rows(
        "place_id, item_id, lot_id, tracked_unit_id, condition, trim_scale(qty)::text",
        "holding ORDER BY qty DESC",
    ) == [
        (room_ids["A"], item_ids["COUNT"], None, None, "fit", "3"),
        (room_ids["B"], item_ids["WEIGHT"], lot_ids["LOT-A"], None, "fit", "1.2"),
        (room_ids["B"], item_ids["WEIGHT"], lot_ids["LOT-B"], None, "fit", "0.05"),
    ]
    assert rows(
        "l.id, l.code, l.item_id, r.precision, r.expiry_first, r.expiry_last",
        "lot l JOIN lot_revision r ON l.id = r.lot_id ORDER BY l.code",
    ) == [
        (lot_ids[name], name, item_ids["WEIGHT"], "day", expiry, expiry)
        for name, expiry in (("LOT-A", "2027-01-01"), ("LOT-B", "2027-02-01"))
    ]

    digest = sha256(PNG).hexdigest()
    filename = f"{digest}.png"
    assert rows("digest, byte_length, media_type", "blob") == [
        (digest, len(PNG), "image/png"),
    ]
    assert rows(
        "item_id, place_id, digest, role, filename, detached", "attachment"
    ) == [
        (item_ids["COUNT"], None, digest, "cover", filename, False),
    ]
    evidence_id = stable("observation", "col-a", "entry-a")
    assert rows(
        "digest, filename, observation_id, observation_revision, room_id, collection_id",
        "intake_evidence_link",
    ) == [(digest, filename, evidence_id, 1, None, None)]
    assert rows(
        "observation_id, revision, source_revision, item_id, place_id, "
        "snapshot->>'status', snapshot->'sourceText'->>'title', needs_review",
        "intake_observation_revision ORDER BY snapshot->>'sourceRef'",
    ) == [
        (
            evidence_id,
            1,
            "1",
            item_ids["COUNT"],
            room_ids["A"],
            "imported",
            "Sample A",
            False,
        ),
        (
            stable("observation", "col-b", "entry-b"),
            1,
            "1",
            item_ids["WEIGHT"],
            room_ids["B"],
            "imported",
            "Sample B",
            False,
        ),
    ]
    assert (
        subprocess.check_output(
            [
                "docker",
                "exec",
                f"{STACK}-disposable-app-1",
                "cat",
                f"/var/lib/kufang/private/{digest}",
            ],
            timeout=10,
        )
        == PNG
    )

    mapping = out / "reconcile-map.json"
    put(
        mapping,
        {
            "schemaVersion": 1,
            "places": places,
            "entries": entries,
            "unitScales": {"ea": 0, "lb": 6},
            "roomScope": ["TEMPLE/A", "TEMPLE/B", "TEMPLE/C"],
            "completeRoomScope": True,
        },
    )
    report = cli_json(
        capsys,
        "reconcile",
        "--register",
        register,
        "--mapping",
        mapping,
        *(arg for path in accepted for arg in ("--accepted", path)),
    )
    assert report == {
        "schemaVersion": 1,
        "matched": True,
        "rooms": 3,
        "items": 2,
        "stockPairs": {"register": 2, "native": 2, "repeatedEqualRows": 0},
        "totalsByUnit": {
            "ea": {"register": "3", "native": "3"},
            "lb": {"register": "1.25", "native": "1.25"},
        },
        "observations": {"register": {"imported": 2}, "native": {"imported": 2}},
        "gaps": {},
    }

    before = replay_state()
    for request, original in requests:
        saved = request.read_bytes()
        replayed = cli_json(capsys, "apply", "--request", request, "--replay")
        assert replayed["meta"] == {"replayed": True, "recoveredByStatus": False}
        assert replayed["data"] == original
        assert request.read_bytes() == saved
        assert replay_state() == before
    print(
        json.dumps(
            {
                "summary": summary,
                "reconciliation": report,
                "exactReplays": len(requests),
                "unchangedTables": len(REPLAY_TABLES),
            },
            ensure_ascii=False,
        )
    )
