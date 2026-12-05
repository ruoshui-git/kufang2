import csv
import hashlib
import json
from pathlib import Path
from uuid import UUID

import pytest

from uploads_v2.source import tree_hash

COLUMNS = [
    "房间",
    "Capture 分组",
    "原始标题",
    "原始数量",
    "单位",
    "状态",
    "批次",
    "Item 编号",
    "线上数量(本房间)",
    "单位(线上)",
    "entry_id",
    "Capture 更新时间",
    "排除原因",
]


def uid(index):
    return str(UUID(int=index))


def put(path, value):
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(value, ensure_ascii=False), encoding="utf-8")


def write_register(path, rows):
    with path.open("w", encoding="utf-8-sig", newline="") as stream:
        writer = csv.DictWriter(stream, COLUMNS)
        writer.writeheader()
        writer.writerows(rows)


def basis(rooms=(), catalog=(), collections=(), observations=(), covers=()):
    return {
        "rooms": list(rooms),
        "catalog": list(catalog),
        "collections": list(collections),
        "observations": list(observations),
        "covers": list(covers),
    }


def item(identifier, code, unit="ea", tracking="none", aliases=(), name="示例物品"):
    return {
        "entity": "item",
        "id": identifier,
        "version": 2,
        "values": {
            "code": code,
            "aliases": list(aliases),
            "baseUnit": unit,
            "tracking": tracking,
            "name": name,
            "retired": False,
            "description": "",
        },
    }


def place(identifier, code, kind="room", parent=None):
    return {
        "entity": "place",
        "id": identifier,
        "version": 6,
        "values": {
            "code": code,
            "label": code,
            "kind": kind,
            "parentId": parent,
            "storable": kind == "room",
        },
    }


def room(identifier, *targets, revision=6, phase="commissioning"):
    return {
        "roomId": identifier,
        "revision": revision,
        "phase": phase,
        "openingEventId": "15",
        "targets": list(targets),
    }


def target(place_id, item_id, amount, *, condition="fit", lot=None, unit=None):
    return {
        "key": {
            "placeId": place_id,
            "itemId": item_id,
            "condition": condition,
            "lotId": lot,
            "unitId": unit,
        },
        "qty": amount,
    }


def snapshot(root: Path) -> dict[str, str]:
    return {
        file.relative_to(root).as_posix(): hashlib.sha256(file.read_bytes()).hexdigest()
        for file in root.rglob("*")
        if file.is_file()
    }


class Batch:
    def __init__(self, root):
        self.root = root / "synthetic-batch"
        self.package = self.root / "package" / "synthetic"
        self.register = root / "register.csv"
        self.mapping = root / "mapping.json"
        self.photo_store = root / "photo-store"
        self.config = {
            "stock_mode": "initial_count",
            "package": "package/synthetic",
            "posting_date": "2026-11-12",
            "posting_time": "16:30:02",
        }
        self.review = {
            "schemaVersion": 1,
            "siteOffset": "-05:00",
            "unitScales": {"ea": 0, "lb": 6},
            "places": {
                "T": {"kind": "temple", "id": uid(1)},
                "T/A": {"kind": "room", "id": uid(2)},
                "T/B": {"kind": "room", "id": uid(3)},
            },
            "locations": {"A": "T/A", "B": "T/B"},
            "roomScope": ["A", "B"],
            "completeRoomScope": True,
            "items": {"SYNTH-X": {"code": "SYNTH-X"}, "SYNTH-Y": {"code": "SYNTH-Y"}},
        }
        self.fixture("warehouses", [{"short_name": "A", "parent_path": ["T"]}])
        self.fixture("new_items", [])
        self.fixture("stock_targets", [])
        self.fixture("media_index", [])
        self.fixture("reuse_existing_items", [])
        put(
            self.package / "00_manifest.json",
            {"schema_version": 2, "package_id": "synthetic"},
        )
        (self.package / "validate_seed.py").write_text(
            "raise RuntimeError('synthetic sentinel')\n"
        )
        write_register(self.register, [])

    def fixture(self, name, value):
        put(self.package / f"fixtures/{name}.json", value)

    def extra(self, config_key, value, name=None):
        relative = name or f"{config_key}.json"
        self.config[config_key] = relative
        put(self.root / relative, value)

    def save(self, members=None):
        if (
            members is not None
            or self.package.is_dir()
            and self.config["package"] == "package/synthetic"
        ):
            self.config["package_sha256"] = tree_hash(
                members if members is not None else snapshot(self.package)
            )
        put(self.root / "batch.json", self.config)
        put(self.mapping, self.review)


@pytest.fixture
def batch(tmp_path):
    return Batch(tmp_path)
