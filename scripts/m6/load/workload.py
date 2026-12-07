"""Open-loop offers, expected command outcomes, and independent ledger reconciliation."""
from collections import Counter, defaultdict
from dataclasses import dataclass, field
from decimal import Decimal
from hashlib import sha256
from http.client import HTTPException
import random
import threading
import time

from fixture import ACTORS, BASE, HISTORY_CUTOFF, actor, arena, core, diff_counts, holding, png, read_holdings
from http_client import check

MIX = {"holdings": 35, "balance": 20, "historical": 10, "receipt": 10, "transfer": 8,
       "issue": 7, "checkout": 4, "settlement": 4, "count": 2}
BUDGET_CLASS = {"holdings": "current", "balance": "current", "historical": "historical",
                "receipt": "ordinary", "transfer": "ordinary", "issue": "ordinary",
                "checkout": "ordinary", "settlement": "ordinary", "count": "ordinary",
                "upload": "upload", "evidence": "ordinary", "csv": "csv_enqueue", "bulk": "bulk"}


@dataclass(frozen=True)
class Offer:
    index: int
    offset: float
    operation: str
    login: str
    main: bool = True


def offers(rate, seconds, peak, *, steady_samples=False):
    block = [name for name, count in MIX.items() for _ in range(count)]
    random.Random(101).shuffle(block)
    result = []
    for i in range(rate * seconds):
        operation = block[i % 100]
        logins = ACTORS if operation in ("holdings", "balance", "historical") else ACTORS[:3]
        result.append(Offer(i, i / rate, operation, logins[i % len(logins)]))
    if peak:
        result += [Offer(10_000 + i, 5, name, login, False)
                   for i, (name, login) in enumerate((("bulk", "west"), ("bulk", "both"),
                                                       ("csv", "admin"), ("csv", "both")))]
        result += [Offer(11_000 + i, 6 + i / 2, "image", ACTORS[i % 3], False) for i in range(20)]
    elif steady_samples:
        # Cover upload and CSV latency in gated steady runs without a concentrated burst.
        result += [Offer(10_000 + i, seconds * fraction, "csv", login, False)
                   for i, (fraction, login) in enumerate(((.25, "admin"), (.75, "both")))]
        result += [Offer(11_000 + i, seconds * (i + 1) / 21, "image", ACTORS[i % 3], False)
                   for i in range(20)]
    return sorted(result, key=lambda offer: (offer.offset, offer.index))


def legs(*rows):
    """Rows are (line number, full key, signed quantity). Allocation number is 1."""
    return [(n, 1, key, Decimal(qty)) for n, key, qty in rows]


@dataclass
class Expectation:
    login: str
    key: str
    command: str
    status: int
    kind: str = ""
    places: tuple = ()
    stock: list = field(default_factory=list)
    loans: list = field(default_factory=list)
    receipt: dict = field(default_factory=dict)
    line_count: int = 0
    evidence: str = ""


@dataclass
class Outcome:
    operation: str
    offered: float
    completed: float | None = None
    request_seconds: float = 0
    requests: list = field(default_factory=list)
    error: str | None = None
    upload_attempts: list = field(default_factory=list)
    queue_seconds: float | None = None


def line(item, qty=1, **extra):
    trace = {"lotId": extra.pop("lotId", None), "unitId": extra.pop("unitId", None)}
    return {"itemId": item, "entryUnit": "s2ea", "qty": str(qty),
            "allocations": [trace | {"qty": str(qty)}]} | extra


def row_key(row):
    return holding(row["placeId"], row["itemId"], row["lotId"], row["unitId"], row["condition"])


def key_body(key):
    return dict(zip(("placeId", "itemId", "lotId", "unitId", "condition"), key))


class Workload:
    def __init__(self, fixture, sessions):
        self.fixture, self.sessions = fixture, sessions
        self.expectations = {}
        self.cases = []
        self.control_counts = Counter()
        self.guard = threading.Lock()
        self.count_lock = threading.Lock()  # No unrelated writes use the count room.
        self.report_intents = {}
        self.image_intents = {}
        self.settlement_plan = {}
        self.rows_by_temple = defaultdict(list)
        self.read_balances = {}
        self.initial_loan_checkout = None
        shelf_temple = {core(c, "shelf", s): core(c, "temple", (s % 8) // 4)
                        for c in range(fixture.scale) for s in range(51)}
        self.place_temple = shelf_temple | {arena("room", i): arena("temple", int(i not in (0, 1, 2, 6, 8)))
                                           for i in range(10)}
        for key, quantity in fixture.holdings.items():
            if key[0] in shelf_temple and quantity > 0:
                self.rows_by_temple[shelf_temple[key[0]]].append((key, quantity))
                self.read_balances.setdefault((shelf_temple[key[0]], key[1]), Decimal(0))
                self.read_balances[shelf_temple[key[0]], key[1]] += quantity
        for rows in self.rows_by_temple.values():
            rows.sort(key=lambda row: (row[0][0], row[0][1], row[0][4], row[0][2] or "", row[0][3] or ""))
        # Each timed settlement has an independently reserved pre-existing loan allocation.
        for offer in offers(12, 180, False):
            if offer.operation == "settlement":
                self.settlement_plan[offer.index] = arena("settlement-allocation", offer.index)

    def remember(self, expected):
        with self.guard:
            identity = (actor(expected.login), expected.command, expected.key)
            if identity in self.expectations:
                raise AssertionError(f"Duplicate expected identity for {expected.command}")
            self.expectations[identity] = expected

    def request(self, result, login, method, route, *, body=None, key=None, query=None,
                headers=None, status=200, error=None):
        response = self.sessions[login].request(method, route, body, key=key, query=query, headers=headers)
        result.requests.append({"method": method, "route": route.split("/", 2)[1],
                                "start": response.started, "end": response.finished,
                                "status": response.status, "code": response.error()})
        result.request_seconds += response.finished - response.started
        check(response, status, error)
        return response

    def receipt(self, result, login, key, body, expected, *, headers=None):
        self.remember(expected)
        response = self.request(result, login, "POST", expected.command[5:].replace(
            "{id}", body.get("_countId", "")), body={k: v for k, v in body.items() if k != "_countId"},
            key=key, status=expected.status, headers=headers)
        if response.headers.get("idempotency-replayed"):
            raise AssertionError("fresh key unexpectedly replayed")
        expected.receipt = response.data()
        return response

    def post(self, result, login, route, key, kind, body, locations, stock, loan=(), evidence=""):
        expected = Expectation(login, key, "POST " + route, 201, kind,
                               tuple(sorted(set(locations))), stock, list(loan),
                               line_count=len(body.get("lines", [])), evidence=evidence)
        return self.receipt(result, login, key, body, expected)

    def setup_loans(self):
        ids = list(self.settlement_plan.values())
        if not ids:
            return
        room, item, member = arena("room", 0), arena("item", 0), arena("member", 0)
        lines = [line(item, **{"from": room, "loanAllocationIds": [allocation]}) for allocation in ids]
        key = arena("idempotency", "initial-loan")
        init = Outcome("setup", time.monotonic())
        post = self.post(init, "admin", "/loans", key, "checkout", {"memberId": member, "lines": lines},
                         [room], legs(*[(i, holding(room, item), -1) for i in range(1, len(ids) + 1)]),
                         [(i, 1, a, "checkout", Decimal(1)) for i, a in enumerate(ids, 1)])
        self.initial_loan_checkout = str(post.data()["eventId"])

    def run(self, offer, start, submitted=None):
        queue_seconds = time.monotonic() - submitted if submitted is not None else None
        result = Outcome(offer.operation, start + offer.offset, queue_seconds=queue_seconds)
        login, index, operation = offer.login, offer.index, offer.operation
        key = arena("idempotency", index)
        try:
            if operation in ("holdings", "balance", "historical"):
                self.read(result, offer)
            elif operation == "count":
                with self.count_lock:
                    self.count(result, login, index)
            elif operation == "image":
                self.image(result, offer)
            elif operation == "csv":
                self.csv(result, offer)
            elif operation == "bulk":
                self.bulk(result, login, index)
            else:
                room, opposite = arena("room", 0), arena("room", 1)
                item, member = arena("item", 0), arena("member", 0)
                source = holding(room, item)
                if operation == "receipt":
                    self.post(result, login, "/receipts", key, "receipt", {"lines": [line(item, to=room)]},
                              [room], legs((1, source, 1)))
                elif operation == "transfer":
                    self.post(result, login, "/transfers", key, "transfer",
                              {"lines": [line(item, **{"from": room, "to": opposite, "condition": "fit"})]},
                              [room, opposite], legs((1, source, -1), (1, holding(opposite, item), 1)))
                elif operation == "issue":
                    self.post(result, login, "/issues", key, "issue", {
                        "purpose": "distribution", "lines": [line(item, **{"from": room, "condition": "fit"})]},
                        [room], legs((1, source, -1)))
                elif operation == "checkout":
                    allocation = arena("checkout-allocation", index)
                    self.post(result, login, "/loans", key, "checkout",
                              {"memberId": member, "lines": [line(item, **{"from": room, "loanAllocationIds": [allocation]})]},
                              [room], legs((1, source, -1)), [(1, 1, allocation, "checkout", Decimal(1))])
                elif operation == "settlement":
                    allocation = self.settlement_plan[index]
                    self.post(result, login, "/settlements", key, "settle", {"lines": [
                        {"loanAllocationId": allocation, "memberId": member, "qty": "1",
                         "lotId": None, "unitId": None, "outcome": "returned", "to": room}]},
                        [room], legs((1, source, 1)), [(1, 1, allocation, "returned", Decimal(-1))])
                else:
                    raise ValueError(f"Unexpected operation {operation}")
            result.completed = time.monotonic()
        except (AssertionError, KeyError, ValueError, HTTPException, OSError) as error:
            result.error = "TIMEOUT" if isinstance(error, TimeoutError) else f"{type(error).__name__}: {error}"
        return result

    def read(self, result, offer):
        cohort = offer.index % self.fixture.scale
        temple_index = (offer.index // 3) % 2 if offer.login in ("admin", "both") else 0
        temple = core(cohort, "temple", temple_index)
        rows = self.rows_by_temple[temple]
        if offer.operation == "balance":
            item = rows[offer.index % len(rows)][0][1]
            body = self.request(result, offer.login, "GET", "/balances",
                                query={"placeId": temple, "itemId": item}).data()
            qty = self.read_balances[temple, item]
            if (body["itemId"] != item or any(Decimal(body[k]) != qty for k in ("fit", "onHand", "accounted"))
                    or any(Decimal(body[k]) != 0 for k in ("damaged", "outstanding"))):
                raise AssertionError("incorrect scoped balance")
            return
        query = {"placeId": temple, "limit": 50}
        if offer.operation == "historical":
            query["asOf"] = HISTORY_CUTOFF
        page = self.request(result, offer.login, "GET", "/holdings", query=query).data()
        actual = [(row_key(row), Decimal(row["qty"])) for row in page["rows"]]
        if actual != rows[:50] or bool(page["nextCursor"]) != (len(rows) > 50):
            raise AssertionError("holding page differs from authorized independent fixture")

    def count(self, result, login, index):
        room, item = arena("room", 2), arena("item", 1)
        key = holding(room, item)
        count_id = arena("count", index)
        preview = Expectation(login, arena("count-preview", index), "POST /counts", 201)
        body = {"id": count_id, "placeIds": [room], "observations": [{"key": key_body(key), "qty": "5000"}]}
        self.receipt(result, login, preview.key, body, preview)
        matching = [row for row in preview.receipt["rows"] if row_key(row["key"]) == key]
        if len(matching) != 1 or matching[0]["baseline"] != "5000":
            raise AssertionError("count review baseline mismatch")
        confirm = Expectation(login, arena("count-confirm", index), "POST /counts/{id}/confirm", 201,
                              "count", (room,))
        self.receipt(result, login, confirm.key, {"reviewDigest": preview.receipt["reviewDigest"],
                                                 "_countId": count_id}, confirm)

    def bulk(self, result, login, index, *, denied=False):
        west = index == 10_000
        room = arena("room", 8 if west else 9)
        items = [arena("item", 5 + (0 if west else 1000) + i) for i in range(1000)]
        body = {"lines": [line(item, to=room) for item in items]}
        key = arena("idempotency", index)
        if denied:
            for entry in body["lines"][:-1]:
                entry["to"] = arena("room", 8)
            self.request(result, "west", "POST", "/receipts", body=body, key=key,
                         status=404, error="NOT_FOUND")
            return
        self.post(result, login, "/receipts", key, "receipt", body, [room],
                  legs(*[(i, holding(room, item), 1) for i, item in enumerate(items, 1)]))

    def image(self, result, offer):
        login, index = offer.login, offer.index
        room, item = arena("room", 1 if login == "west" else 4), arena("item", 2)
        payload = png(index, 512 * 1024)
        digest = sha256(payload).hexdigest()
        key = arena("upload", index)
        exp = Expectation(login, key, "POST /uploads", 201)
        self.remember(exp)
        upload = self.sessions[login].upload("/uploads", payload, key,
            {"Content-Type": "image/png", "X-Content-Sha256": digest}, result.upload_attempts)
        first_attempt = result.upload_attempts[0]["start"]
        result.requests.append({"method": "POST", "route": "uploads", "start": first_attempt,
                                "end": upload.finished, "offer": result.offered,
                                "status": upload.status, "code": upload.error()})
        result.request_seconds += upload.finished - first_attempt
        check(upload, 201)
        exp.receipt = upload.data()
        if exp.receipt["digest"] != digest or exp.receipt["bytes"] != len(payload):
            raise AssertionError("upload SHA-256 or byte count mismatch")
        body = {"lines": [line(item, to=room)],
                "evidence": [{"uploadId": exp.receipt["uploadId"], "filename": "s2.png", "required": True}]}
        offer_to_post = time.monotonic()
        evidence = self.post(result, login, "/receipts", arena("evidence", index), "receipt", body,
                             [room], legs((1, holding(room, item), 1)), evidence=digest)
        if len(evidence.data()["attachmentIds"]) != 1:
            raise AssertionError("evidence receipt did not return one attachment")
        self.image_intents[digest] = (login, evidence.data()["attachmentIds"][0], evidence.finished)
        result.requests[-1]["offer"] = offer_to_post

    def csv(self, result, offer):
        result_name = Expectation(offer.login, arena("csv", offer.index), "POST /reports", 202)
        report = self.receipt(result, offer.login, result_name.key, {"filters": {"asOf": HISTORY_CUTOFF}},
                              result_name)
        if report.data()["status"] != "queued":
            raise AssertionError("CSV did not acknowledge queued state")
        self.report_intents[report.data()["id"]] = (offer.login, report.finished)

    def controls(self):
        """Scoped denials, conflict/replay, and an effective cutoff across a count boundary."""
        result = Outcome("controls", time.monotonic())
        hidden = arena("room", 3)
        self.request(result, "west", "GET", "/holdings", query={"placeId": hidden}, status=404, error="NOT_FOUND")
        self.request(result, "viewer", "POST", "/reports", body={"filters": {"placeId": arena("room", 0)}},
                     key=arena("denied", "report"), status=403, error="FORBIDDEN")
        self.bulk(result, "west", 12_000, denied=True)
        place, item = arena("room", 2), arena("item", 2)
        key = arena("control", "overlap")
        body = {"lines": [line(item, to=place)]}
        expectation = Expectation("admin", key, "POST /receipts", 201, "receipt", (place,),
                                  legs((1, holding(place, item), 1)), line_count=1)
        self.remember(expectation)
        # Race two exact attempts for one accepted command identity.
        from concurrent.futures import ThreadPoolExecutor
        with ThreadPoolExecutor(max_workers=2) as pool:
            futures = [pool.submit(self.sessions["admin"].request, "POST", "/receipts", body, key=key)
                       for _ in range(2)]
            replies = [check(future.result(), 201) for future in futures]
        self.control_counts["201 exact replay race"] += len(replies)
        replies.sort(key=lambda r: bool(r.headers.get("idempotency-replayed")))
        expectation.receipt = replies[0].data()
        if (replies[0].headers.get("idempotency-replayed") or
                replies[1].headers.get("idempotency-replayed") != "true" or
                replies[1].data() != expectation.receipt):
            raise AssertionError("concurrent exact replay created a second effect or lost its receipt")
        self.request(result, "admin", "POST", "/receipts", body={"lines": [line(item, 2, to=place)]},
                     key=key, status=409, error="KEY_CONFLICT")
        self.count(result, "admin", "boundary")
        query = {"placeId": place, "itemId": item, "asOf": HISTORY_CUTOFF}
        balance = self.request(result, "admin", "GET", "/balances", query=query).data()
        if Decimal(balance["fit"]) != self.fixture.holdings[holding(place, item)]:
            raise AssertionError("effective cutoff includes later receipt")
        self.request(result, "admin", "POST", "/receipts",
                     body={"effectiveAt": BASE, "lines": [line(item, to=place)]},
                     key=arena("denied", "boundary"), status=409, error="COUNT_BOUNDARY")
        self.control_counts.update(f"{req['status']} {req['code'] or 'OK'}" for req in result.requests)
        self.cases.extend(["hidden holding", "forbidden report", "denied 1000-line post", "concurrent exact replay",
                           "changed key conflict", "historical cutoff", "count boundary"])

    def expected_commands(self):
        return [{"actor": e.login, "command": e.command, "key": e.key, "status": e.status, "eventKind": e.kind,
                 "lineCount": e.line_count, "places": e.places, "evidenceSha256": e.evidence or None,
                 "stock": [(line, allocation, key, str(qty)) for line, allocation, key, qty in e.stock],
                 "loans": [(line, allocation, key, outcome, str(qty))
                           for line, allocation, key, outcome, qty in e.loans]}
                for _, e in sorted(self.expectations.items())]

    def reconcile(self, stack):
        projected = self.fixture.holdings.copy()
        for expectation in self.expectations.values():
            for _, _, key, qty in expectation.stock:
                projected[key] = projected.get(key, Decimal(0)) + qty
        holdings = read_holdings(stack)
        holding_difference = None if holdings == projected else diff_counts(holdings, projected, "final full-key holdings")
        receipt_rows = stack.rows("SELECT actor_id,command,request_key,http_status,response->'data' AS data FROM request_receipt")
        actual = {(r["actor_id"], r["command"], r["request_key"]): r for r in receipt_rows}
        actual_ids, expected_ids = actual.keys(), self.expectations.keys()
        if actual_ids != expected_ids:
            difference = (f"receipt identities: {len(expected_ids - actual_ids)} absent, "
                          f"{len(actual_ids - expected_ids)} extra")
            raise AssertionError("; ".join(filter(None, (difference, holding_difference))))
        expected_events = {}
        for key, expectation in self.expectations.items():
            row = actual[key]
            if row["http_status"] != expectation.status or row["data"] != expectation.receipt:
                raise AssertionError(f"Durable receipt/outcome mismatch at {expectation.command}")
            if expectation.kind:
                event_id = int(row["data"]["eventId"])
                if event_id in expected_events:
                    raise AssertionError("Different keys shared one event")
                expected_events[event_id] = expectation
        after = self.fixture.initial_event
        event_rows = stack.rows(f"""
            SELECT e.id,e.kind,e.actor_id,
                ARRAY(SELECT ep.place_id FROM event_place ep WHERE ep.event_id=e.id ORDER BY ep.place_id) AS places,
                (SELECT count(*) FROM event_line l WHERE l.event_id=e.id) AS lines,
                (SELECT count(*) FROM allocation a WHERE a.event_id=e.id) AS allocations,
                (SELECT count(*) FROM audit a WHERE a.event_id=e.id AND a.action='post') AS audits,
                (SELECT a.digest FROM attachment a WHERE a.event_id=e.id AND a.required LIMIT 1) AS digest,
                (SELECT count(*) FROM attachment a WHERE a.event_id=e.id) AS attachment_count
            FROM event e WHERE e.id>{after}
        """)
        if {r["id"] for r in event_rows} != set(expected_events):
            raise AssertionError("Unexpected or missing event, including possible denied partial post")
        for row in event_rows:
            e = expected_events[row["id"]]
            if (row["kind"], row["actor_id"], tuple(row["places"]), row["lines"], row["allocations"],
                    row["audits"], row["digest"] or "", row["attachment_count"]) != (
                    e.kind, actor(e.login), e.places, e.line_count, e.line_count, 1, e.evidence, int(bool(e.evidence))):
                raise AssertionError(f"Event metadata, atomic lines, attachments or audit mismatch for {e.kind}")
        actual_stock = Counter((row["event_id"], row["line_no"], row["allocation_no"],
                                holding(row["place_id"], row["item_id"], row["lot_id"], row["tracked_unit_id"], row["condition"]),
                                Decimal(row["qty"]))
                               for row in stack.rows(f"""
            SELECT d.event_id,d.line_no,d.allocation_no,h.place_id,h.item_id,h.lot_id,h.tracked_unit_id,h.condition,d.qty::text
            FROM stock_delta d JOIN holding h ON h.id=d.holding_id WHERE d.event_id>{after}
        """))
        expected_stock = Counter((event, *leg) for event, e in expected_events.items() for leg in e.stock)
        compare_counter(actual_stock, expected_stock, "signed stock legs")
        actual_loans = Counter((r["event_id"], r["line_no"], r["allocation_no"], r["loan_allocation_id"],
                                r["outcome"], Decimal(r["qty"]))
                               for r in stack.rows("SELECT event_id,line_no,allocation_no,loan_allocation_id,outcome,qty::text FROM loan_delta"))
        expected_loans = Counter((event, *leg) for event, e in expected_events.items() for leg in e.loans)
        compare_counter(actual_loans, expected_loans, "loan legs")
        open_loans = defaultdict(Decimal)
        for (_, _, _, allocation, _, qty), count in expected_loans.items():
            open_loans[allocation] += qty * count
        if dict(open_loans) != {r["id"]: Decimal(r["remaining"]) for r in
                                stack.rows("SELECT id,remaining::text FROM loan_allocation")}:
            raise AssertionError("loan allocation remainder mismatch")
        serials = stack.rows("""
            SELECT p.tracked_unit_id,h.place_id,h.condition FROM serial_presence p
            JOIN holding h ON h.id=p.holding_id WHERE p.to_event_id IS NULL
        """)
        if {(r["tracked_unit_id"], r["place_id"], r["condition"]) for r in serials} != {
            (arena("unit", n), arena("room", n), "fit") for n in range(2)
        }:
            raise AssertionError("serial custody mismatch")
        if holding_difference:
            raise AssertionError(holding_difference)
        return {"holdingKeys": len(holdings), "zeroKeys": sum(qty == 0 for qty in holdings.values()),
                "receipts": len(actual), "events": len(expected_events),
                "stockLegs": sum(expected_stock.values()), "loanLegs": sum(expected_loans.values()),
                "openLoanAllocations": sum(qty > 0 for qty in open_loans.values())}, expected_events


def compare_counter(actual, expected, name):
    if actual != expected:
        raise AssertionError(f"{name}: {sum((expected-actual).values())} absent, {sum((actual-expected).values())} extra")
