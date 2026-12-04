"""Migration-owner fixture setup. Only the test setup calls these functions."""

import hashlib
from dataclasses import dataclass
from datetime import timedelta

from .seeds import ACCOUNTS, GLOBAL, SCOPED, ident, key
from .wire import CLOCK, b64, instant


@dataclass(frozen=True)
class Principal:
    id: str
    session: str
    csrf: str


def principal(name):
    tokens = [hashlib.sha256(f"p3a synthetic {kind}/{name}".encode()).digest()
              for kind in ("session", "csrf")]
    id_ = "00000000-0000-4000-8000-000000000007" if name == "cursor-golden" else ident(f"identity/{name}")
    return Principal(id_, *(b64(value) for value in tokens))


def token_digest(kind, name):
    token = hashlib.sha256(f"p3a synthetic {kind}/{name}".encode()).digest()
    return hashlib.sha256(token).hexdigest()


def seed_principals(conn, names):
    many(conn, "INSERT INTO kufang.account (id,login,password_hash,enabled) VALUES (%s,%s,%s,%s)",
         [(principal(name).id, f"synthetic-{name}", "synthetic-session-fixture", name != "disabled")
          for name in names])
    many(conn, "INSERT INTO kufang.auth_session VALUES (%s,%s,1,%s,%s)",
         [(token_digest("session", name), principal(name).id, token_digest("csrf", name),
           instant(CLOCK) + timedelta(days=100)) for name in names])


def prepare(conn):
    fixture_accounts = (*ACCOUNTS, "a-no-catalog")
    with conn.transaction():
        conn.execute("LOCK TABLE kufang.account IN SHARE ROW EXCLUSIVE MODE")
        # A run owns a fresh migrated database. Any populated domain table aborts setup.
        for table in ("account", "place", "item", "event", "request_receipt", "auth_session", "unit",
                      "member", "donor"):
            if conn.execute(f"SELECT EXISTS (SELECT FROM kufang.{table})").fetchone()[0]:
                raise ValueError("contract setup requires a fresh database with canonical schema only")
        conn.execute("SET LOCAL search_path TO kufang, public")
        conn.execute("ALTER TABLE event ALTER COLUMN id RESTART WITH 42")
        many(conn, "INSERT INTO unit VALUES (%s,%s,%s)",
             [("ea", "Each", 0), ("lb", "Pound", 2), ("pk", "Package", 0), ("mg", "Milligram", 6)])
        seed_principals(conn, fixture_accounts)
        grants = []
        for name in ACCOUNTS:
            if name in ("admin", "ab-operator", "no-recovery", "approver"):
                scoped = set(SCOPED)
                if name == "no-recovery":
                    scoped.remove("recover_custody")
                    scoped.remove("backdate")
                if name == "approver":
                    scoped = {"read", "approve"}
                grants.extend((principal(name).id, grant, None) for grant in sorted(scoped))
            grants.append((principal(name).id, "catalog_read", None))
        grants.extend((principal("admin").id, grant, None) for grant in GLOBAL if grant != "catalog_read")
        many(conn, "INSERT INTO capability VALUES (%s,%s,%s,'direct')", grants)


def many(conn, statement, values):
    with conn.cursor() as cursor:
        cursor.executemany(statement, values)


class Fixture:
    def __init__(self, conn, name, *, live=True, same_room=False, shelf=False,
                 live_at="2026-08-01T00:00:00Z"):
        self.conn = conn
        self.name = name
        self.live_at = live_at
        self.temple_a, self.temple_b = [self.id("temple", i) for i in range(2)]
        self.a, self.b, self.c = [self.id("leaf", i) for i in range(3)]
        self.room_a = self.id("room", 0) if same_room or shelf else self.a
        self.members = [self.id("member", i) for i in range(3)]
        self.donor = self.id("donor", 0)
        with conn.transaction():
            conn.execute("SET LOCAL search_path TO kufang, public")
            for i, temple in enumerate((self.temple_a, self.temple_b)):
                conn.execute("INSERT INTO place (id,code,label,kind,storable) VALUES (%s,%s,%s,'temple',false)",
                             (temple, f"SYN-{name}-{i}", "Synthetic temple"))
            if shelf or same_room:
                self.room(self.room_a, self.temple_a, live, storable=False)
                self.shelf(self.a, self.room_a, "A")
                if same_room:
                    self.shelf(self.b, self.room_a, "B")
                else:
                    self.room(self.b, self.temple_b, True)
            else:
                self.room(self.a, self.temple_a, live)
                self.room(self.b, self.temple_b, True)
            self.room(self.c, self.temple_a, True)
            many(conn, "INSERT INTO member VALUES (%s,%s,%s)",
                 [(id_, f"Synthetic borrower {i}", i != 2) for i, id_ in enumerate(self.members)])
            conn.execute("INSERT INTO donor VALUES (%s,'Synthetic donor',true)", (self.donor,))
            for name in ("a-operator", "a-viewer", "a-no-catalog"):
                grants = tuple(g for g in SCOPED if g != "backdate") if name == "a-operator" else ("read",)
                many(conn, "INSERT INTO capability VALUES (%s,%s,%s,'direct')",
                     [(principal(name).id, grant, self.temple_a) for grant in grants])

    def id(self, group, index):
        return ident(f"case/{self.name}/{group}/{index}")

    def actor(self, label, *scoped):
        """Seed a case-owned session with catalog read and the listed Temple A grants."""
        name = f"case/{self.name}/{label}"
        account_id = principal(name).id
        with self.conn.transaction():
            seed_principals(self.conn, (name,))
            many(self.conn, "INSERT INTO kufang.capability VALUES (%s,%s,%s,'direct')",
                 [(account_id, "catalog_read", None),
                  *((account_id, grant, self.temple_a) for grant in scoped)])
        return name

    def room(self, room, parent, live, storable=True):
        self.conn.execute(
            "INSERT INTO kufang.place (id,parent_id,room_id,code,label,kind,storable,phase,live_at)"
            " VALUES (%s,%s,%s,%s,%s,'room',%s,%s,%s)",
            (room, parent, room, room, "Synthetic room", storable,
             "live" if live else "commissioning", self.live_at if live else None),
        )

    def shelf(self, shelf, room, code):
        self.conn.execute(
            "INSERT INTO kufang.place (id,parent_id,room_id,code,label,kind,storable)"
            " VALUES (%s,%s,%s,%s,%s,'shelf',true)", (shelf, room, room, code, "Synthetic shelf"),
        )

    def item(self, index=0, *, tracking="none", base="ea", name=None, factor=None, code=None, alias=None):
        item = self.id("item", index)
        with self.conn.transaction():
            self.conn.execute(
                "INSERT INTO kufang.item (id,name,base_unit,tracking,is_set)"
                " VALUES (%s,%s,%s,%s,%s)",
                (item, name or f"Synthetic {self.name}.{index}", base, tracking, tracking == "serial"),
            )
            self.conn.execute("INSERT INTO kufang.item_code VALUES (%s,%s,true)",
                              (code or f"SYN-{self.name.upper()}-{index}", item))
            if alias:
                self.conn.execute("INSERT INTO kufang.item_code VALUES (%s,%s,false)", (alias, item))
            if factor is not None:
                self.conn.execute("INSERT INTO kufang.conversion VALUES (%s,'pk',%s)", (item, factor))
        return item

    def bulk_items(self, size):
        items = [self.id("item", i) for i in range(size)]
        with self.conn.transaction():
            many(self.conn, "INSERT INTO kufang.item (id,name,base_unit,tracking) VALUES (%s,%s,'ea','none')",
                 [(item, f"Synthetic {self.name} bulk {i}") for i, item in enumerate(items)])
            many(self.conn, "INSERT INTO kufang.item_code VALUES (%s,%s,true)",
                 [(f"SYN-{self.name.upper()}-{i}", item) for i, item in enumerate(items)])
        return items

    def lot(self, item, index, *, precision="unknown", first=None, last=None):
        lot = self.id("lot", index)
        with self.conn.transaction():
            self.conn.execute("INSERT INTO kufang.lot VALUES (%s,%s,%s)", (lot, item, f"SYN-LOT-{index}"))
            self.conn.execute(
                "INSERT INTO kufang.lot_revision (lot_id,revision,expiry_first,expiry_last,precision)"
                " VALUES (%s,1,%s,%s,%s)", (lot, first, last, precision),
            )
        return lot

    def unit(self, item, index, *, manufacturer=None):
        unit = self.id("unit", index)
        self.conn.execute("INSERT INTO kufang.tracked_unit (id,item_id,asset_tag,manufacturer_serial) VALUES (%s,%s,%s,%s)",
                          (unit, item, f"SYN-{self.name.upper()}-SET-{index}", manufacturer))
        return unit

    def stock_key(self, item, *, place=None, lot=None, unit=None, condition="fit"):
        return key(place or self.a, item, lot, unit, condition)


def prior_receipt(conn, place, item, qty, at, *, event_id=None, holding_id=None):
    """Supply a documented pre-existing receipt without changing place revisions."""
    with conn.transaction():
        conn.execute("SET LOCAL search_path TO kufang,public")
        actor = principal("admin").id
        if event_id is None:
            event_id = conn.execute("""
                INSERT INTO event (kind,effective_at,recorded_at,actor_id)
                VALUES ('receipt',%s,%s,%s) RETURNING id
            """, (at, at, actor)).fetchone()[0]
        else:
            conn.execute("""
                INSERT INTO event (id,kind,effective_at,recorded_at,actor_id) OVERRIDING SYSTEM VALUE
                VALUES (%s,'receipt',%s,%s,%s)
            """, (event_id, at, at, actor))
        if holding_id is None:
            holding_id = conn.execute("""
                INSERT INTO holding (item_id,place_id,condition,qty)
                VALUES (%s,%s,'fit',%s) RETURNING id
            """, (item, place, qty)).fetchone()[0]
        else:
            conn.execute("""
                INSERT INTO holding (id,item_id,place_id,condition,qty) OVERRIDING SYSTEM VALUE
                VALUES (%s,%s,%s,'fit',%s)
            """, (holding_id, item, place, qty))
        conn.execute("INSERT INTO event_place VALUES (%s,%s,'[]')", (event_id, place))
        conn.execute("INSERT INTO event_line VALUES (%s,1,%s,'ea',%s,1,%s,'receipt',false)",
                     (event_id, item, qty, qty))
        conn.execute("INSERT INTO allocation VALUES (%s,1,1,%s,NULL,NULL,NULL,%s)", (event_id, item, qty))
        conn.execute("""
            INSERT INTO stock_delta (event_id,line_no,allocation_no,effective_at,holding_id,qty)
            VALUES (%s,1,1,%s,%s,%s)
        """, (event_id, at, holding_id, qty))
        conn.execute("""
            INSERT INTO audit (actor_id,at,object_type,object_key,action,event_id,evidence)
            VALUES (%s,%s,'event',%s,'post',%s,'{}')
        """, (actor, at, str(event_id), event_id))
    return event_id
