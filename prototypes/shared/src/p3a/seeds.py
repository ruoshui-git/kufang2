"""Synthetic input manifests from CONTRACTS §4. This module does no I/O to an engine."""

import hashlib
import random
import struct
import zlib
from collections import Counter
from datetime import timedelta
from decimal import Decimal
from pathlib import Path
from uuid import UUID, uuid5

import rfc8785

from .wire import CLOCK, decimal_text, instant, instant_text

NAMESPACE = UUID("c30b4773-620c-5485-95a8-65e7fefdbc04")
VERSION = 1
SEED = 101
OPENING = instant("2026-09-01T16:00:00Z")
ACCOUNTS = ("admin", "a-operator", "ab-operator", "a-viewer", "approver", "no-recovery", "disabled")
SCOPED = (
    "read", "receipt", "issue", "dispose", "transfer", "lend", "settle", "damage", "repair",
    "count", "adjust", "correct", "recover_custody", "backdate", "commission", "retire_place",
    "approve", "report", "attach",
)
GLOBAL = ("catalog_read", "catalog_write", "manage_grants")


def ident(path):
    return str(uuid5(NAMESPACE, path))


def key(place, item, lot=None, unit=None, condition="fit"):
    return {"placeId": place, "itemId": item, "lotId": lot, "unitId": unit, "condition": condition}


def png(index):
    """One RGB pixel. Use a stored DEFLATE block for stable bytes across zlib versions."""
    def chunk(name, content):
        crc = zlib.crc32(name + content)
        return struct.pack(">I", len(content)) + name + content + struct.pack(">I", crc)

    pixel = b"\x00" + index.to_bytes(3, "big")
    data = b"\x78\x01\x01\x04\x00\xfb\xff" + pixel + struct.pack(">I", zlib.adler32(pixel))
    return (
        b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", 1, 1, 8, 2, 0, 0, 0))
        + chunk(b"IDAT", data) + chunk(b"IEND", b"")
    )


def cohort(index):
    def uid(entity, n):
        return ident(f"cohort/{index}/{entity}/{n}")

    places = []
    for n in range(112):
        if n < 2:
            kind, parent, room = "temple", None, None
        elif n < 10:
            kind, parent, room = "area", uid("place", (n - 2) // 4), None
        elif n < 61:
            kind, parent, room = "room", uid("place", 2 + (n - 10) % 8), uid("place", n)
        else:
            kind = "shelf"
            parent = room = uid("place", n - 51)
        places.append({
            "id": uid("place", n), "kind": kind, "parentId": parent, "roomId": room,
            "storable": kind == "shelf", "code": f"C{index}-{n}", "label": f"Synthetic place {index}.{n}",
        })

    items = [
        {"id": uid("item", i), "code": f"SYN-{index}-{i}", "name": f"Synthetic item {index}.{i}",
         "baseUnit": "lb" if i >= 551 else "ea", "tracking": "lot" if i < 4 else "none"}
        for i in range(559)
    ]
    owners = (0, 0, 1, 1, 2, 3)
    primary_lot = {0: 0, 1: 2, 2: 4, 3: 5}
    lots = [{"id": uid("lot", n), "code": f"SYN-L{n}", "itemId": items[i]["id"]}
            for n, i in enumerate(owners)]

    pairs = [(i, i % 51, primary_lot.get(i)) for i in range(559)]
    pairs.extend((i, i % 51, n) for i, n in ((0, 1), (1, 3)))
    extras = (
        (i, shelf, None) for i in range(4, 559) for shelf in range(51) if shelf != i % 51
    )
    for _, pair in zip(range(172), extras):
        pairs.append(pair)
    holdings = []
    for n, (item, shelf, lot) in enumerate(pairs):
        qty = Decimal(1 + n % 17) if n < 655 else Decimal(0)
        if 551 <= n < 557:
            qty += Decimal("0.25")
        holding = key(uid("place", 61 + shelf), items[item]["id"], None if lot is None else lots[lot]["id"])
        holdings.append({"key": holding, "qty": decimal_text(qty)})
    shelves = {place["id"]: [] for place in places if place["storable"]}
    for row in holdings:
        if row["qty"] != "0":
            shelves[row["key"]["placeId"]].append(row)
    openings = [
        {"roomId": uid("place", 10 + s), "effectiveAt": instant_text(OPENING + timedelta(minutes=s)),
         "targets": shelves[uid("place", 61 + s)]}
        for s in range(51)
    ]
    # Reuse bytes across distinct item parents. The schema also requires distinct bytes per parent.
    attachments = [
        {"id": uid("attachment", i), "itemId": items[i % 559]["id"],
         "placeId": uid("place", 61 + i % 559 % 51), "image": i // 559}
        for i in range(2992)
    ]
    return {"items": items, "places": places, "lots": lots, "holdings": holdings,
            "openings": openings, "attachments": attachments}


def arena():
    def uid(entity, n):
        return ident(f"arena/{entity}/{n}")

    rooms = [
        {"id": uid("room", i), "temple": uid("temple", i % 2), "phase": "live" if i < 6 else "commissioning"}
        for i in range(8)
    ]
    items = [uid("item", i) for i in range(5)]
    stocks = [
        {"key": key(rooms[i]["id"], item), "qty": "100000"}
        for i in range(6) for item in items[:3]
    ]
    lots = [
        {"id": uid("lot", i), "itemId": items[3], "precision": precision, "first": first, "last": last}
        for i, (precision, first, last) in enumerate((
            ("day", "2026-10-14", "2026-10-14"), ("day", "2026-10-15", "2026-10-15"),
            ("month", "2026-10-01", "2026-10-31"), ("unknown", None, None),
        ))
    ]
    stocks.extend({"key": key(rooms[0]["id"], items[3], lot["id"]), "qty": "10000"} for lot in lots)
    units = [{"id": uid("tracked-unit", i), "itemId": items[4], "assetTag": f"SYN-ARENA-SET-{i}"}
             for i in range(2)]
    stocks.extend({"key": key(rooms[0]["id"], items[4], unit=unit["id"]), "qty": "1"} for unit in units)
    stocks.append({"key": key(rooms[0]["id"], items[0], condition="damaged"), "qty": "10000"})
    pools = [[uid("receipt-item", i * 1000 + n) for n in range(1000)] for i in range(2)]
    permutation = ["holdings"] * 35 + ["balances"] * 20 + ["history"] * 10 + ["receipt"] * 10
    permutation += ["transfer"] * 8 + ["issue"] * 7 + ["checkout"] * 4 + ["settle"] * 4 + ["count"] * 2
    random.Random(SEED).shuffle(permutation)
    return {"rooms": rooms, "items": items, "lots": lots, "units": units, "holdings": stocks,
            "members": [uid("member", i) for i in range(4)], "receiptPools": pools, "mix": permutation}


def history(index):
    """1000 transfers per day, paired outbound/return on each of 20 days."""
    room_a, room_b = [ident(f"cohort/{index}/place/{n}") for n in (65, 66)]
    item = ident(f"cohort/{index}/item/4")
    for day in range(20):
        start = instant("2026-09-10T16:00:00Z") + timedelta(days=day)
        for tick in range(1000):
            source, destination = (room_a, room_b) if tick % 2 == 0 else (room_b, room_a)
            yield {"id": ident(f"history/{index}/transfer/{day * 1000 + tick}"),
                   "effectiveAt": instant_text(start + timedelta(seconds=tick)),
                   "from": source, "to": destination, "itemId": item, "qty": "1"}


def sections(scale, include_history):
    if scale not in (1, 10, 100):
        raise ValueError("scale must be 1, 10 or 100")
    yield "accounts", {name: ident(f"identity/{name}") for name in ACCOUNTS}
    yield "arena", arena()
    for index in range(scale):
        yield "core", cohort(index)
        if include_history:
            for event in history(index):
                yield "history", event


def manifest(scale, include_history=False, stream=None):
    counts = Counter()
    histogram = Counter()
    canonical = hashlib.sha256()
    for section, value in sections(scale, include_history):
        encoded = rfc8785.dumps({"section": section, "value": value}) + b"\n"
        canonical.update(encoded)
        if stream is not None:
            stream.write(encoded)
        if section == "history":
            counts["history.events"] += 1
            counts["history.stockDeltas"] += 2
        elif section == "core":
            counts.update({f"core.{name}": len(rows) for name, rows in value.items()})
            positive = [row for row in value["holdings"] if row["qty"] != "0"]
            counts.update({"core.positiveHoldings": len(positive),
                           "core.zeroHoldings": len(value["holdings"]) - len(positive),
                           "core.openingLines": sum(len(row["targets"]) for row in value["openings"]),
                           "core.lotItems": len({lot["itemId"] for lot in value["lots"]}),
                           "core.fractionalHoldings": sum("." in row["qty"] for row in positive),
                           "core.wholeHoldings": sum("." not in row["qty"] for row in positive),
                           "core.groupingPlaces": sum(not row["storable"] for row in value["places"]),
                           "core.storablePlaces": sum(row["storable"] for row in value["places"])})
            histogram.update(row["image"] for row in value["attachments"])
        elif section == "arena":
            counts.update({f"arena.{name}": len(rows) for name, rows in value.items()})
            counts["arena.receiptPoolItems"] = sum(map(len, value["receiptPools"]))
        else:
            counts["accounts"] = len(value)
    source_hash = hashlib.sha256(Path(__file__).read_bytes()).hexdigest()
    return {
        "version": VERSION, "seed": SEED, "clock": CLOCK, "scale": scale,
        "generatorSha256": source_hash, "fixtureSha256": canonical.hexdigest(), "counts": dict(counts),
        "images": {
            "digests": {hashlib.sha256(png(i)).hexdigest(): {"bytes": len(png(i)), "associations": n}
                        for i, n in sorted(histogram.items())},
            "dedupRatio": {"associations": sum(histogram.values()), "blobs": len(histogram)},
        },
    }
