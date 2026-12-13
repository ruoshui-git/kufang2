import json

import pytest
from conftest import basis, item, place, put, uid
from test_snapshot import build_seed_inputs

from uploads_v2 import cli
from uploads_v2.model import InputError, stable
from uploads_v2.planner import plan_batch
from uploads_v2.source import load_inputs

ROOT = "All Item Groups"
TOP_LEVEL = tuple(f"Samples {i:02}" for i in range(14))
LEAF = "Sample Subgroup"


@pytest.fixture
def seed_inputs(tmp_path):
    return build_seed_inputs(tmp_path)


def plan_fixture(batch, catalog=()):
    batch.save()
    inputs = load_inputs(batch.root, batch.register, batch.mapping, None)
    return plan_batch(inputs, 1, None, None, basis(catalog=catalog))["plan"]


@pytest.mark.parametrize("declare_root", [False, True])
def test_planner_elides_root_even_when_referenced_by_a_later_batch(batch, declare_root):
    similar_label = "All Item Groups Archive"
    batch.review["categories"] = {
        ROOT: {"id": uid(21)},
        similar_label: {"sourceKey": "archive"},
        "Child": {"sourceKey": "child"},
        "Existing": {"id": uid(22)},
    }
    fixtures = [
        {"name": similar_label, "parent": ROOT},
        {"name": "Child", "parent": similar_label},
    ]
    batch.fixture(
        "categories",
        ([{"name": ROOT, "parent": ""}] if declare_root else []) + fixtures,
    )
    batch.fixture(
        "new_items",
        [
            {"seed_key": "SYNTH-X", "item_name": "Synthetic X", "item_group": ROOT},
            {"seed_key": "SYNTH-Y", "item_name": "Synthetic Y", "item_group": "Child"},
        ],
    )
    item_mapping = batch.review["items"]
    item_mapping.update(
        {
            "FROM-ROOT": {"id": uid(10), "code": "FROM-ROOT"},
            "TO-ROOT": {"id": uid(11), "code": "TO-ROOT"},
        }
    )
    batch.extra(
        "existing_item_updates_file",
        {
            "FROM-ROOT": {
                "from": {"item_group": ROOT},
                "to": {"item_group": "Existing"},
            },
            "TO-ROOT": {"from": {"item_group": "Existing"}, "to": {"item_group": ROOT}},
        },
    )
    from_root = item(uid(10), "FROM-ROOT")
    to_root = item(uid(11), "TO-ROOT")
    to_root["values"]["categoryId"] = uid(22)
    catalog = [
        from_root,
        place(uid(2), "A", parent=uid(1)),
        to_root,
        {
            "entity": "category",
            "id": uid(22),
            "version": 1,
            "values": {"label": "Existing", "parentId": None},
        },
    ]
    changes = {row["id"]: row for row in plan_fixture(batch, catalog)["catalog"]}
    assert uid(21) not in changes
    archive_id = stable("category", "archive")
    child_id = stable("category", "child")
    assert {
        identifier: row["values"]
        for identifier, row in changes.items()
        if row["entity"] == "category"
    } == {
        archive_id: {"label": similar_label, "parentId": None},
        child_id: {"label": "Child", "parentId": archive_id},
        uid(22): {},
    }
    assert changes[stable("item", "SYNTH-X")]["values"]["categoryId"] is None
    assert changes[stable("item", "SYNTH-Y")]["values"]["categoryId"] == child_id
    assert changes[uid(10)]["values"] == {"categoryId": uid(22)}
    assert changes[uid(11)]["values"] == {"categoryId": None}

    from_root["values"]["categoryId"] = archive_id
    with pytest.raises(InputError, match="disagrees with guarded prior value"):
        plan_fixture(batch, catalog)


@pytest.mark.parametrize(
    ("fixtures", "error"),
    [
        ([{"name": ROOT}, {"name": ROOT}], "duplicate identity"),
        ([{"name": ROOT, "parent": "Parent"}], "root is nested"),
        ([{"name": ROOT, "rename_from": "Parent"}], "reviewed rename"),
        ([{"name": "Renamed", "rename_from": ROOT}], "reviewed rename"),
    ],
)
def test_planner_refuses_ambiguous_root_and_renames(batch, fixtures, error):
    batch.fixture("categories", fixtures)
    with pytest.raises(InputError, match=error):
        plan_fixture(batch)


def read_json(path):
    return json.loads(path.read_bytes())


def reshape_taxonomy(seed_inputs, *, declare_root):
    _, _, _, _, projection, catalog, _ = seed_inputs
    source = read_json(projection)
    source["item_groups"] = [
        {"name": name, "parent_item_group": ROOT if declare_root else None}
        for name in TOP_LEVEL
    ] + [{"name": LEAF, "parent_item_group": TOP_LEVEL[0]}]
    if declare_root:
        source["item_groups"].append({"name": ROOT, "parent_item_group": None})
    assignments = {
        "COUNT": ROOT if declare_root else TOP_LEVEL[1],
        "WEIGHT": LEAF,
        "RETIRED": TOP_LEVEL[2],
    }
    export = read_json(catalog)
    for row in source["items"]:
        row["item_group"] = assignments[row["item_code"]]
    for row in export["items"]:
        row["category"] = assignments[row["item_code"]]
    put(projection, source)
    put(catalog, export)


def category_id(name):
    return stable("category", "uploads-item-group:" + name)


@pytest.mark.parametrize("declare_root", [False, True])
def test_snapshot_preserves_the_exact_normalized_forest(
    seed_inputs, declare_root, capsys
):
    reshape_taxonomy(seed_inputs, declare_root=declare_root)
    args, out, *_ = seed_inputs
    assert cli.main(args) == 0
    report = json.loads(capsys.readouterr().out)
    assert report["positivePairs"] == 2
    assert report["totalsByUnit"] == {"ea": "3", "lb": "1.25"}
    assert report["catalogMedia"] == report["mappedObservations"] == 1

    changes = []
    for part in read_json(out / "snapshot-manifest.private.json")["parts"]:
        folder = out / part["path"]
        assert ROOT not in read_json(folder / "mapping.json")["categories"]
        fixtures = folder / "package/fixtures"
        for row in read_json(fixtures / "categories.json"):
            assert row["name"] != ROOT and row["parent"] != ROOT
        for row in read_json(fixtures / "new_items.json"):
            assert row["item_group"] != ROOT
        plan = read_json(folder / "offline-plan.private.json")["plan"]
        changes.extend(row for row in plan["catalog"] if row["operation"] == "create")
    assert {
        row["id"]: row["values"] for row in changes if row["entity"] == "category"
    } == {
        **{category_id(name): {"label": name, "parentId": None} for name in TOP_LEVEL},
        category_id(LEAF): {"label": LEAF, "parentId": category_id(TOP_LEVEL[0])},
    }
    assert {
        row["values"]["code"]: row["values"]["categoryId"]
        for row in changes
        if row["entity"] == "item"
    } == {
        "COUNT": None if declare_root else category_id(TOP_LEVEL[1]),
        "WEIGHT": category_id(LEAF),
        "RETIRED": category_id(TOP_LEVEL[2]),
    }


@pytest.mark.parametrize(
    ("problem", "error"),
    [
        ("duplicate", "duplicate identity"),
        ("nested", "root is nested"),
        ("missing", "category parent is missing"),
        ("disagreement", "catalog item metadata disagrees"),
    ],
)
def test_snapshot_checks_raw_root_and_assignments(seed_inputs, problem, error, capsys):
    reshape_taxonomy(seed_inputs, declare_root=True)
    args, out, _, _, projection, catalog, _ = seed_inputs
    source = read_json(projection)
    root = source["item_groups"][-1]
    if problem == "duplicate":
        source["item_groups"].append(root)
    elif problem == "nested":
        root["parent_item_group"] = TOP_LEVEL[0]
    elif problem == "missing":
        source["item_groups"].pop()
    else:
        export = read_json(catalog)
        export["items"][0]["category"] = TOP_LEVEL[0]
        put(catalog, export)
    put(projection, source)
    assert cli.main(args) == 1
    assert error in json.loads(capsys.readouterr().out)["error"]["message"]
    assert not out.exists()
