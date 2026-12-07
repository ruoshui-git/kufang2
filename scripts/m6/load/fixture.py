"""Synthetic inputs and an independent full-key ledger for the S2 fixture."""
from collections import Counter
from dataclasses import dataclass, field
from datetime import datetime, timezone
from decimal import Decimal
import hashlib
from pathlib import Path
import secrets
import struct
from uuid import UUID, uuid5
import zlib

HERE = Path(__file__).resolve().parent
NAMESPACE = UUID("c30b4773-620c-5485-95a8-65e7fefdbc04")
BASE = "2026-10-15T16:00:00.000000Z"
HISTORY_CUTOFF = "2026-10-14T16:00:00.000000Z"
PROCESS = ("read", "receipt", "transfer", "issue", "lend", "settle", "count",
           "adjust", "backdate", "attach", "report", "open_stock", "commission")
ACTORS = ("admin", "west", "both", "viewer")
GALLERY_IMAGES = 6


def uid(path):
    return str(uuid5(NAMESPACE, path))


def core(cohort, kind, index):
    return uid(f"cohort/{cohort}/{kind}/{index}")


def arena(kind, index):
    return uid(f"m6/workload/{kind}/{index}")


def actor(login):
    return arena("actor", login)


def instant():
    return datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%S.%fZ")


def text(value):
    return "'" + str(value).replace("'", "''") + "'"


def values(rows):
    return ",\n".join("(" + ",".join(
        "NULL" if v is None else str(v) if isinstance(v, (int, Decimal)) else text(v)
        for v in row) + ")" for row in rows)


def holding(place, item, lot=None, unit=None, condition="fit"):
    return place, item, lot, unit, condition


def cohort_holdings(cohort):
    """Independent §4 enumeration. Retained zeros have keys and an exact quantity."""
    pairs = [(i, i % 51, i if i < 4 else None) for i in range(559)]
    pairs += [(0, 0, 4), (1, 1, 5)]
    pairs += [(i, shelf, None) for i in range(4, 8) for shelf in range(51) if i != shelf][:172]
    for index, (item, shelf, lot) in enumerate(pairs):
        qty = Decimal(1 + index % 17 if index < 655 else 0)
        if index < 559 and 551 <= item < 557:
            qty += Decimal("0.25")
        yield holding(core(cohort, "shelf", shelf), core(cohort, "item", item),
                      None if lot is None else core(cohort, "lot", lot)), qty


def png(index, size=None):
    """Generate a distinct RGB image. A private ancillary chunk supplies exact padding."""
    def chunk(kind, payload):
        return (struct.pack(">I", len(payload)) + kind + payload
                + struct.pack(">I", zlib.crc32(kind + payload)))
    edge = 384 if size else 16
    colour = (index * 7 % 256, index * 11 % 256, index * 19 % 256)
    pixels = (b"\0" + bytes(colour) * edge) * edge
    result = b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", edge, edge, 8, 2, 0, 0, 0))
    result += chunk(b"IDAT", zlib.compress(pixels))
    end = chunk(b"IEND", b"")
    if size:
        result += chunk(b"kuFg", bytes(size - len(result) - len(end) - 12))
    return result + end


def install_original(stack, payload):
    digest = hashlib.sha256(payload).hexdigest()
    stack.app_php("require 'vendor/autoload.php'; App\\Domain\\Media\\Media::durable(stream_get_contents(STDIN), $argv[1]);",
                  digest, input=payload)
    return digest, len(payload), "image/png", BASE


def arena_holdings():
    rows = {
        holding(arena("room", room), arena("item", item)): Decimal(5000)
        for room, item in [(0, 0), (1, 0), (2, 1), (3, 0), (4, 0), (1, 2),
                           (2, 2), (5, 2), (8, 0), (9, 0)]
    }
    rows[holding(arena("room", 0), arena("item", 3), arena("lot", 0))] = Decimal(5)
    rows[holding(arena("room", 0), arena("item", 3), arena("lot", 1))] = Decimal(6)
    rows[holding(arena("room", 0), arena("item", 0), condition="damaged")] = Decimal(3)
    for number in range(2):
        rows[holding(arena("room", number), arena("item", 4), unit=arena("unit", number))] = Decimal(1)
    return rows


@dataclass
class Fixture:
    scale: int
    holdings: dict = field(init=False)
    password: str = field(default_factory=lambda: secrets.token_urlsafe(32), repr=False)
    initial_event: int = field(init=False, default=0)
    gallery_bytes: Counter = field(init=False, default_factory=Counter)

    def __post_init__(self):
        self.holdings = {key: qty for cohort in range(self.scale) for key, qty in cohort_holdings(cohort)}
        self.holdings.update(arena_holdings())

    def seed(self, stack):
        password_hash = stack.app_php(
            "require 'vendor/autoload.php'; echo App\\Domain\\Access\\Session::hash(stream_get_contents(STDIN));",
            input=self.password.encode()).decode()
        gallery = [install_original(stack, png(i + 1)) for i in range(GALLERY_IMAGES)] if self.scale else []
        self.gallery_bytes = Counter(row[1] for row in gallery)
        stack.sql(f"""
            DO $$ BEGIN
                IF to_regnamespace('kufang_disposable') IS NULL OR EXISTS (SELECT FROM account)
                THEN RAISE EXCEPTION 'S2 seed requires an empty disposable database'; END IF;
            END $$;
            INSERT INTO account (id,login,password_hash) VALUES
              {values((actor(a), 's2-' + a, password_hash) for a in (*ACTORS, 'approver'))};
            INSERT INTO unit (code,label,quantity_scale) VALUES ('s2ea','Synthetic each',0),('s2lb','Synthetic lb',2);
        """)
        if self.scale:
            stack.sql("CREATE EXTENSION IF NOT EXISTS pgcrypto;")
            for cohort in range(self.scale):
                seed = (HERE / "core.sql").read_text()
                seed = seed.replace("{{cohort}}", str(cohort))
                seed = seed.replace("{{actor}}", text(actor("admin")))
                seed = seed.replace("{{gallery}}", values((index, row[0]) for index, row in enumerate(gallery)))
                if cohort == 0:
                    stack.sql("INSERT INTO blob (digest,byte_length,media_type,created_at) VALUES " + values(gallery) + ";")
                stack.sql(seed, timeout=180)
        self.seed_arena(stack)
        self.initial_event = int(stack.sql("SELECT coalesce(max(id),0) FROM event;", output=True))
        stack.sql("ANALYZE;")

    def seed_arena(self, stack):
        places = []
        for i in range(2):
            places.append((arena("temple", i), None, None, f"S2-T{i}", f"Synthetic temple {i}",
                           "temple", "false", None, None))
        for i in range(10):
            temple = 0 if i in (0, 1, 2, 6, 8) else 1
            is_live = i not in (6, 7)
            places.append((arena("room", i), arena("temple", temple), arena("room", i),
                           f"S2-R{i}", f"Synthetic room {i}", "room", "true",
                           "live" if is_live else "commissioning", BASE if is_live else None))
        items = [(arena("item", i), f"S2 synthetic item {i}", "s2ea",
                  "lot" if i == 3 else "serial" if i == 4 else "none") for i in range(2005)]
        grants = [(actor(login), "catalog_read", None, "direct") for login in ACTORS]
        grants += [(actor("admin"), name, None, "direct") for name in PROCESS]
        for login, modes in (("west", PROCESS), ("both", PROCESS), ("viewer", ("read",))):
            temples = [arena("temple", 0)]
            if login == "both":
                temples.append(arena("temple", 1))
            temples += [core(c, "temple", j) for c in range(self.scale)
                        for j in range(2 if login == "both" else 1)]
            grants += [(actor(login), name, place, "direct") for place in temples for name in modes]
        grants.append((actor("approver"), "approve", arena("temple", 0), "direct"))
        stack.sql(f"""
            BEGIN;
            INSERT INTO place (id,parent_id,room_id,code,label,kind,storable,phase,live_at) VALUES {values(places)};
            INSERT INTO capability (account_id,name,place_id,mode) VALUES {values(grants)};
            INSERT INTO item (id,name,base_unit,tracking) VALUES {values(items)};
            INSERT INTO item_code (code,item_id,canonical) VALUES
                {values((f"S2-I{i:04}", item[0], "true") for i, item in enumerate(items))};
            INSERT INTO member (id,display_name) VALUES
                {values((arena("member", i), f"Synthetic borrower {i}") for i in range(4))};
            INSERT INTO tracked_unit (id,item_id,asset_tag) VALUES
                {values((arena("unit", i), arena("item", 4), f"S2-TAG-{i}") for i in range(2))};
            INSERT INTO lot (id,item_id,code) VALUES
                {values((arena("lot", i), arena("item", 3), f"S2-LOT-{i}") for i in range(2))};
            INSERT INTO lot_revision(lot_id,revision,precision,expiry_first,expiry_last) VALUES
                {values((arena("lot", i), 1, "day", d, d) for i, d in enumerate(("2026-09-01", "2037-01-01")))};
            CREATE TEMP TABLE s2_arena(place uuid,item uuid,lot uuid,unit uuid,condition text,qty numeric) ON COMMIT DROP;
            INSERT INTO s2_arena VALUES {values((*key, qty) for key, qty in arena_holdings().items())};
            INSERT INTO holding (place_id,item_id,lot_id,tracked_unit_id,condition,qty) SELECT * FROM s2_arena;
            CREATE TEMP TABLE s2_open ON COMMIT DROP AS
              SELECT DISTINCT place, nextval(pg_get_serial_sequence('event','id')) id FROM
                (SELECT DISTINCT place FROM s2_arena) AS places;
            INSERT INTO event (id,kind,effective_at,recorded_at,actor_id)
               OVERRIDING SYSTEM VALUE SELECT id,'opening','2026-09-01T16:00Z','2026-09-01T16:00Z',
                 {text(actor("admin"))} FROM s2_open;
            INSERT INTO event_place SELECT o.id,o.place,jsonb_build_array(p.code) FROM s2_open o JOIN place p ON p.id=o.place;
            CREATE TEMP TABLE s2_lines ON COMMIT DROP AS
              SELECT h.*,o.id AS event_id,row_number() OVER (PARTITION BY o.id ORDER BY h.id)::integer AS line
              FROM holding h JOIN s2_open o ON h.place_id=o.place;
            INSERT INTO event_line (event_id,line_no,item_id,entry_unit,entered_qty,factor,base_qty,purpose)
              SELECT event_id,line,item_id,'s2ea',qty,1,qty,'opening' FROM s2_lines;
            INSERT INTO allocation SELECT event_id,line,1,item_id,lot_id,
                CASE WHEN lot_id IS NULL THEN NULL ELSE 1 END,tracked_unit_id,qty FROM s2_lines;
            INSERT INTO stock_delta (event_id,line_no,allocation_no,effective_at,holding_id,qty)
              SELECT event_id,line,1,'2026-09-01T16:00Z',id,qty FROM s2_lines;
            INSERT INTO serial_presence (tracked_unit_id,from_event_id,ord_span,holding_id)
              SELECT tracked_unit_id,event_id,numrange(
                  extract(epoch FROM '2026-09-01T16:00Z'::timestamptz)*1000000*10000000000000000000+event_id,NULL,'[)'),id
              FROM s2_lines WHERE tracked_unit_id IS NOT NULL;
            INSERT INTO audit (actor_id,at,object_type,object_key,action,event_id,evidence)
              SELECT {text(actor("admin"))},'2026-09-01T16:00Z','event',id::text,'post',id,'{{}}' FROM s2_open;
            COMMIT;
        """)

    def verify_seed(self, stack):
        if self.scale:
            checks = stack.rows("""
                SELECT (SELECT count(*) FROM item WHERE name LIKE 'Synthetic cohort %') AS core_items,
                (SELECT count(*) FROM place WHERE label LIKE 'Synthetic cohort %') AS core_places,
                (SELECT count(*) FROM lot WHERE code LIKE 'CORE-%') AS core_lots,
                (SELECT count(*) FROM lot_revision r JOIN lot l ON r.lot_id=l.id WHERE l.code LIKE 'CORE-%') AS lot_revisions,
                (SELECT count(*) FROM attachment WHERE role='gallery') AS associations,
                (SELECT count(*) FROM event_line l JOIN event e ON l.event_id=e.id WHERE e.note='S2 core opening') AS opening_lines,
                (SELECT count(*) FROM holding h JOIN item i ON h.item_id=i.id WHERE i.name LIKE 'Synthetic cohort %') AS core_keys
            """)[0]
            expected = dict(core_items=559, core_places=112, core_lots=6, lot_revisions=6,
                            associations=2992, opening_lines=655, core_keys=733)
            if checks != {key: count * self.scale for key, count in expected.items()}:
                raise AssertionError(f"Scaled fixture mismatch: {checks}")
        else:
            checks = {}
        actual = read_holdings(stack)
        if actual != self.holdings:
            raise AssertionError(diff_counts(actual, self.holdings, "seed holdings"))
        return checks | {"totalHoldings": len(actual), "seedEventsThrough": self.initial_event,
                         "galleryDistinctFilesByLength": dict(self.gallery_bytes),
                         "galleryAssociationsPerObject": self.scale * 2992 / GALLERY_IMAGES}


def read_holdings(stack):
    return {
        holding(r["place_id"], r["item_id"], r["lot_id"], r["tracked_unit_id"], r["condition"]):
            Decimal(r["qty"])
        for r in stack.rows("SELECT place_id,item_id,lot_id,tracked_unit_id,condition,qty::text FROM holding")
    }


def diff_counts(actual, expected, subject):
    return (f"{subject}: {len(set(expected)-set(actual))} absent, "
            f"{len(set(actual)-set(expected))} extra, "
            f"{sum(actual[k] != expected[k] for k in actual.keys() & expected.keys())} different")
