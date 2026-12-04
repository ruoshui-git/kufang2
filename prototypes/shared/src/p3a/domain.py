"""Sequential P3a scenarios. Every denial checks committed business state."""

from .commands import (at, checkout, condition_move, correction, effects, expect_balance, from_line,
                       issue, line, move, receipt, settle, time_at)
from .oracle import Key, LegacyRow, legacy_balance, minor
from .setup import principal
from .wire import CLOCK, FILTER, cursor, instant


def reversals(case):
    f = case.fixture()
    item = f.item()
    source = f.stock_key(item)
    target = f.stock_key(item, place=f.b)
    case.mutate("/receipts", receipt(item, f.a, "5"))
    transfer = case.posted(case.mutate("/transfers", move(item, f.a, f.b, "4")), kind="transfer",
                           effects=effects((source, "-4"), (target, "4")), places=(f.a, f.b))
    issued = case.mutate("/issues", issue(item, f.b, "3"))["eventId"]
    reverse = correction("reverse")
    path = f"/events/{transfer}/corrections"
    case.mutate(path, reverse, status=409, code=("DEPENDENCY", "INSUFFICIENT_STOCK"))
    case.posted(case.mutate(f"/events/{issued}/corrections", reverse), kind="reverse", original=issued,
                effects=effects((target, "3")))
    request_key = case.request_key()
    posted = case.mutate(path, reverse, request_key=request_key)
    case.posted(posted, kind="reverse", original=transfer, effects=effects((target, "-4"), (source, "4")))
    case.equal(case.mutate(path, reverse, request_key=request_key, replay=True), posted, "reverse replay")
    case.mutate(path, reverse, status=409, code="ALREADY_COMPENSATED")
    expect_balance(case, item, f.a, "5")
    expect_balance(case, item, f.b, "0")

    loan = f.id("loan", 0)
    lent = case.mutate("/loans", checkout(item, f.a, f.members[0], loan, "4"))["eventId"]
    case.mutate("/settlements", settle(loan, f.members[0], f.a, "2"))
    case.mutate(f"/events/{lent}/corrections", reverse, status=409, code="DEPENDENCY")
    expect_balance(case, item, f.a, "3", outstanding="2")


def loan_only_inverse_authorization(case):
    f = case.fixture()
    item, stock_item = f.item(), f.item(1)
    loan = f.id("loan", 0)
    member = f.members[0]
    case.mutate("/receipts", receipt(item, f.a, "3"))
    checkout_id = case.mutate("/loans", checkout(item, f.a, member, loan, "2"))["eventId"]
    settlement = case.posted(case.mutate("/settlements", settle(loan, member, qty="2", outcome="lost")),
                             kind="settle", places=(f.a,), effects=())
    expect_balance(case, item, f.a, "1", outstanding="0")

    actor = "a-viewer"
    actor_id = principal(actor).id

    def grant(name):
        case.seed.execute("INSERT INTO kufang.capability VALUES (%s,%s,%s,'direct')", (actor_id, name, f.a))

    grant("correct")
    reverse = correction("reverse")
    path = f"/events/{settlement}/corrections"
    case.mutate(path, reverse, actor=actor, status=403, code="FORBIDDEN", field=None)
    grant("settle")
    event = case.posted(case.mutate(path, reverse, actor=actor), kind="reverse",
                        original=settlement, places=(f.a,), effects=())
    expect_balance(case, item, f.a, "1", outstanding="2")
    allocation, = case.get(f"/loans/{checkout_id}")["allocations"]
    case.equal((allocation["id"], allocation["remaining"]), (loan, "2"), "lost inverse restores the original loan")
    with case.db.snapshot():
        deltas = case.db.rows("SELECT loan_allocation_id::text AS id,qty,outcome FROM loan_delta WHERE event_id=%s",
                              (event,))
    case.equal(deltas, [{"id": loan, "qty": 2, "outcome": "reverse"}], "exact loan-only inverse leg")

    grant("receipt")
    received = case.mutate("/receipts", receipt(stock_item, f.a))["eventId"]
    path = f"/events/{received}/corrections"
    case.mutate(path, reverse, actor=actor, status=403, code="FORBIDDEN", field=None)
    case.posted(case.mutate(path, reverse), kind="reverse", original=received, places=(f.a,),
                effects=effects((f.stock_key(stock_item), "-1")))
    case.reconcile()


def damage_and_loans(case):
    f = case.fixture()
    item = f.item(tracking="lot")
    lot, wrong_lot = [f.lot(item, i) for i in range(2)]
    first, second = [f.id("loan", i) for i in range(2)]
    case.mutate("/receipts", receipt(item, f.a, "8", lot=lot))
    case.mutate("/loans", checkout(item, f.a, f.members[0], first, "6", lot=lot, due="2028-02-29"))
    second_post = case.mutate("/loans", checkout(item, f.a, f.members[1], second, "2", lot=lot))
    case.mutate("/loans", checkout(item, f.a, f.members[2], f.id("loan", 2), "1", lot=lot),
                status=409, code="DEPENDENCY", field="/memberId")
    rows = []
    for outcome, qty, to in (("returned", "2", f.a), ("damaged", "1", f.a), ("lost", "2", None)):
        rows += settle(first, f.members[0], to, qty, outcome=outcome, lot=lot)["lines"]
    posted = case.mutate("/settlements", at(rows))
    fit = f.stock_key(item, lot=lot)
    damaged = f.stock_key(item, lot=lot, condition="damaged")
    case.posted(posted, kind="settle", effects=effects((fit, "2"), (damaged, "1")))
    case.mutate("/settlements", settle(first, f.members[0], f.a, "2", lot=lot), status=409,
                code="LOAN_REMAINDER", field="/lines/0")
    cumulative = (settle(first, f.members[0], f.a, lot=lot)["lines"]
                  + settle(first, f.members[0], outcome="lost", lot=lot)["lines"])
    case.mutate("/settlements", at(cumulative), status=409, code="LOAN_REMAINDER", field="/lines/1")
    case.mutate("/settlements", settle(first, f.members[0], f.a, lot=wrong_lot),
                status=409, code="DEPENDENCY", field="/lines/0")
    case.mutate("/settlements", settle(second, f.members[0], f.a, lot=lot),
                status=409, code="DEPENDENCY", field="/lines/0")
    case.mutate("/settlements", at(settle(first, f.members[0], f.a, lot=lot)["lines"]
                                  + settle(second, f.members[1], f.a, lot=lot)["lines"]))
    loan = case.get(f"/loans/{second_post['eventId']}")
    case.equal(loan["allocations"][0]["remaining"], "1", "other borrower has independent remainder")
    arrival_a = str(next(row["id"] for row in case.db.effect(posted["eventId"]) if row["condition"] == "damaged"))
    damage = case.mutate("/damage", condition_move(item, f.a, f.a, "2", lot=lot))
    arrival_b = str(next(row["id"] for row in case.db.effect(damage["eventId"]) if row["qty"] > 0))
    sources = [{"deltaId": arrival_a, "qty": "1"}, {"deltaId": arrival_b, "qty": "2"}]
    invalid = move(item, f.a, f.b, "3", lot=lot, uses=sources[:1])
    # Repair's wire line lacks a condition. Transfer's wire condition is retained.
    for row in invalid["lines"]:
        del row["condition"]
    case.mutate("/repairs", invalid, status=422, code="ALLOCATION_MISMATCH",
                field="/lines/0/allocations/0/damageFrom")
    wrong_source = condition_move(item, f.b, f.b, lot=lot, uses=[{"deltaId": arrival_a, "qty": "1"}])
    case.mutate("/repairs", wrong_source, status=409, code="DEPENDENCY",
                field="/lines/0/allocations/0/damageFrom/0")
    transfer = case.mutate("/transfers", move(item, f.a, f.b, "3", lot=lot, condition="damaged", uses=sources))
    arrival_c = str(next(row["id"] for row in case.db.effect(transfer["eventId"]) if row["qty"] > 0))
    repair = move(item, f.b, f.b, "1", lot=lot, uses=[{"deltaId": arrival_c, "qty": "1"}])
    del repair["lines"][0]["condition"]
    repaired = case.mutate("/repairs", repair)
    case.mutate(f"/events/{transfer['eventId']}/corrections", correction("reverse"),
                status=409, code=("DEPENDENCY", "INSUFFICIENT_STOCK"))
    case.mutate(f"/events/{repaired['eventId']}/corrections", correction("reverse"))
    case.mutate(f"/events/{transfer['eventId']}/corrections", correction("reverse"))
    case.mutate("/issues", issue(item, f.a, "1", lot=lot, condition="damaged", purpose="dispose",
                               uses=[{"deltaId": arrival_a, "qty": "1"}]))
    expect_balance(case, item, f.a, "2", damaged="2", outstanding="1")
    case.equal(case.get("/losses", placeId=f.a)["rows"][0]["qty"], "2", "lost settlement retains exact quantity")


def party_eligibility(case):
    f = case.fixture()
    item = f.item()
    case.mutate("/receipts", receipt(item, f.a, "2") | {"donorId": f.donor})
    loan_id = f.id("loan", 0)
    valid = checkout(item, f.a, f.members[0], loan_id)
    case.mutate("/loans", valid | {"memberId": f.id("unknown-member", 0)}, status=404, code="NOT_FOUND")
    case.mutate("/loans", valid | {"memberId": f.members[2]},
                status=409, code="DEPENDENCY", field="/memberId")
    case.mutate("/loans", valid)
    case.seed.execute("UPDATE kufang.member SET active=false WHERE id=%s", (f.members[0],))
    case.mutate("/settlements", settle(loan_id, f.id("unknown-member", 1), f.a),
                status=404, code="NOT_FOUND")
    case.mutate("/settlements", settle(loan_id, f.members[0], f.a))
    expect_balance(case, item, f.a, "2")
    case.mutate("/receipts", receipt(item, f.a) | {"donorId": f.id("unknown-donor", 0)},
                status=404, code="NOT_FOUND")
    case.seed.execute("UPDATE kufang.donor SET active=false WHERE id=%s", (f.donor,))
    case.mutate("/receipts", receipt(item, f.a) | {"donorId": f.donor},
                status=409, code="DEPENDENCY", field="/donorId")


def expiry(case):
    f = case.fixture()
    item = f.item(tracking="lot")
    expired = f.lot(item, 0, precision="day", first="2026-10-14", last="2026-10-14")
    inclusive = f.lot(item, 1, precision="day", first="2026-10-15", last="2026-10-15")
    uncertain = f.lot(item, 2, precision="month", first="2026-10-01", last="2026-10-31")
    unknown = f.lot(item, 3)
    for lot in (expired, inclusive, uncertain, unknown):
        response = case.mutate("/receipts", receipt(item, f.a, "4", lot=lot))
        case.equal(response["expiredLotIds"], [lot] if lot == expired else [], "receipt expiry evidence")
    case.mutate("/receipts", receipt(item, f.a, "1", lot=expired))
    arrival = case.mutate("/damage", condition_move(item, f.a, f.a, lot=expired))
    credit, = [row for row in case.db.effect(arrival["eventId"]) if row["qty"] > 0]
    case.mutate("/issues", issue(item, f.a, lot=expired, uses=[{"deltaId": str(credit["id"]), "qty": "1"}]),
                status=422, code="ALLOCATION_MISMATCH", field="/lines/0/allocations/0/damageFrom")
    for qty in ("2", "40"):
        case.mutate("/issues", issue(item, f.a, qty, lot=expired), status=409,
                    code="EXPIRED_CONFIRMATION_REQUIRED", field="/lines/0/confirmExpired")
    case.posted(case.mutate("/issues", issue(item, f.a, "1", lot=expired, confirmExpired=True)),
                kind="issue", effects=effects((f.stock_key(item, lot=expired), "-1")))
    case.mutate("/transfers", move(item, f.a, f.b, "1", lot=expired))
    case.mutate("/loans", checkout(item, f.a, f.members[0], f.id("loan", 0), lot=expired))
    case.mutate("/issues", issue(item, f.a, "1", lot=expired, purpose="dispose"))
    fefo = case.get("/fefo", itemId=item, placeId=f.a)
    case.equal([(row["lotId"], row["expiry"]) for row in fefo["rows"]],
               [(inclusive, "valid"), (uncertain, "uncertain"), (unknown, "unknown")], "FEFO and expiry precision")
    case.equal([row["lotId"] for row in case.get("/holdings", itemId=item, expiry="unknown")["rows"]],
               [unknown], "unknown expiry filter")
    case.mutate("/issues", issue(item, f.a, "1", lot=unknown))
    case.mutate("/issues", issue(item, f.a, "1", lot=inclusive))
    midnight = "2026-10-16T04:00:00.000000Z"
    case.mutate("/issues", issue(item, f.a, "1", lot=inclusive, when=midnight),
                headers={"X-P3A-Clock": midnight}, status=409, code="EXPIRED_CONFIRMATION_REQUIRED",
                field="/lines/0/confirmExpired")
    case.mutate("/issues", issue(item, f.a, "1", lot=inclusive, when="2026-10-16T03:59:59.999999Z"),
                headers={"X-P3A-Clock": midnight})


def unconfigured_entry_unit(case):
    f = case.fixture()
    weight = f.item(base="lb")
    packages = f.item(1, factor="2")
    weight_line = line(weight, "1", base="lb", to=f.a)
    package_line = line(packages, "2", base="pk", allocation_qty="4", to=f.a)
    valid = at([weight_line, package_line])
    # Pounds are a known unit and valid on the first line. Only the second item lacks that conversion.
    unconfigured = at([weight_line, package_line | {"entryUnit": "lb"}])
    request_key = case.request_key()
    case.mutate("/receipts", unconfigured | {"effectiveAt": time_at(6)}, request_key=request_key,
                status=422, code="INVALID_TIME")
    case.mutate("/receipts", unconfigured, request_key=request_key,
                status=422, code="UNREPRESENTABLE_QTY", field="/lines/1/entryUnit")
    posted = case.mutate("/receipts", valid, request_key=request_key)
    case.posted(posted, kind="receipt", line_count=2,
                effects=effects((f.stock_key(weight), "1"), (f.stock_key(packages), "4")))


def retired_line_precedence(case):
    f = case.fixture()
    retired, active = f.item(), f.item(1)
    member, loan = f.members[0], f.id("loan", 0)
    case.mutate("/receipts", receipt(retired, f.a, "4"))
    case.seed.execute("UPDATE kufang.item SET retired=true WHERE id=%s", (retired,))
    for route, body, kind, expected in (
        ("/receipts", receipt(retired, f.a, "4"), "receipt", effects((f.stock_key(active), "4"))),
        ("/transfers", move(retired, f.a, f.b), "transfer",
         effects((f.stock_key(active), "-1"), (f.stock_key(active, place=f.b), "1"))),
        ("/loans", checkout(retired, f.a, member, loan), "checkout", effects((f.stock_key(active), "-1"))),
    ):
        entry, = body["lines"]
        key = case.request_key()
        case.mutate(route, body | {"lines": [entry | {"entryUnit": "unknown-unit"}]}, request_key=key,
                    status=422, code="UNREPRESENTABLE_QTY", field="/lines/0/entryUnit")
        case.mutate(route, body, request_key=key, status=409, code="DEPENDENCY", field="/lines/0/itemId")
        posted = case.mutate(route, body | {"lines": [entry | {"itemId": active}]}, request_key=key, status=201)
        case.posted(posted, kind=kind, effects=expected, line_count=1)
    expect_balance(case, retired, f.a, "4")
    expect_balance(case, active, f.a, "2", outstanding="1")


def conversion_and_catalog(case):
    f = case.fixture()
    packages = f.item(2, factor="2")
    key = case.request_key()
    case.mutate("/receipts", receipt(packages, f.a, "1.5", base="pk", allocation_qty="3"), request_key=key,
                status=422, code="UNREPRESENTABLE_QTY", field="/lines/0/qty")
    valid = case.mutate("/receipts", receipt(packages, f.a, "2", base="pk", allocation_qty="4"), request_key=key)
    case.posted(valid, kind="receipt", effects=effects((f.stock_key(packages), "4")), line_count=1)
    expect_balance(case, packages, f.a, "4")
    item = f.item(base="lb", factor="1.005", code="SYN-OLD", alias="SYN-LEGACY", name="Synthetic %_ label")
    original = case.get(f"/items/{item}")
    case.mutate("/receipts", receipt(item, f.a, "1", base="pk", allocation_qty="1.005"), status=422,
                code="UNREPRESENTABLE_QTY", field="/lines/0/qty")
    case.mutate("/receipts", receipt(item, f.a, "1.5", base="pk", allocation_qty="1.5075"), status=422,
                code="UNREPRESENTABLE_QTY", field="/lines/0/qty")
    response = case.mutate("/receipts", receipt(item, f.a, "2", base="pk", allocation_qty="2.0100"))
    event = case.posted(response, kind="receipt", effects=effects((f.stock_key(item), "2.01")), line_count=1)
    expect_balance(case, item, f.a, "2.01", base="lb")
    changed = {name: value for name, value in original.items() if name not in ("id", "version", "aliases")}
    changed |= {"code": "SYN-NEW", "expectedVersion": 1, "conversions": [{"entryUnit": "pk", "factor": "1.10"}]}
    revised = case.mutate(f"/items/{item}", changed, method="PUT", status=200)
    case.equal(revised["aliases"], ["SYN-LEGACY", "SYN-OLD"], "former canonical and omitted aliases retained")
    for code in ("SYN-OLD", "SYN-NEW", "SYN-LEGACY"):
        case.equal(case.get("/scan", code_query=code), {"type": "item", "id": item, "itemId": item}, "stable scan")
    case.mutate(f"/items/{item}", changed, method="PUT", status=409, code="STALE_VERSION")
    reuse = {name: value for name, value in original.items() if name not in ("version", "retired")}
    reuse |= {"id": f.id("item", 1), "aliases": [], "code": "SYN-OLD"}
    case.mutate("/items", reuse, status=409, code="IDENTITY_CONFLICT")
    case.mutate(f"/items/{item}", changed | {"expectedVersion": 2, "retired": True}, method="PUT",
                status=409, code="REFERENCE_IN_USE")
    case.mutate(f"/items/{item}", changed | {"expectedVersion": 2, "baseUnit": "ea"}, method="PUT",
                status=409, code="REFERENCE_IN_USE")
    case.mutate("/receipts", receipt(item, f.a, "1", base="pk", allocation_qty="1.1"))
    reversal = case.mutate(f"/events/{event}/corrections", correction("reverse"))
    case.posted(reversal, kind="reverse", original=event, effects=effects((f.stock_key(item), "-2.01")))
    expect_balance(case, item, f.a, "1.1", base="lb")
    with case.db.snapshot():
        factors = case.db.rows("SELECT factor FROM event_line WHERE event_id=ANY(%s::bigint[]) ORDER BY event_id",
                               ([event, reversal["eventId"]],))
    case.equal([minor(row["factor"]) for row in factors], [1005000, 1005000], "reverse retains posted factor")
    case.equal(len(case.get("/holdings", q="%_")["rows"]), 1, "literal SQL wildcard characters")
    case.equal(case.get("/holdings", q="_%")["rows"], [], "no wildcard expansion")
    loan = f.id("loan", 0)
    case.mutate("/loans", checkout(item, f.a, f.members[0], loan, "1.1", base="lb"))
    case.mutate(f"/items/{item}", changed | {"expectedVersion": 2, "retired": True}, method="PUT",
                status=409, code="REFERENCE_IN_USE")
    case.mutate("/settlements", settle(loan, f.members[0], f.a, "1.1"))
    case.mutate("/issues", issue(item, f.a, "1.1", base="lb"))
    case.mutate(f"/items/{item}", changed | {"expectedVersion": 2, "retired": True}, method="PUT", status=200)
    case.equal(case.get(f"/events/{event}"), response, "retirement preserves authorized original")


def scoped(case):
    f = case.fixture()
    item = f.item()
    hidden = f.item(1)
    foreign = case.mutate("/receipts", receipt(hidden, f.b, "7"))
    own = case.mutate("/receipts", receipt(item, f.a, "5"), actor="a-operator")
    case.equal(case.get(f"/events/{own['eventId']}", actor="a-viewer"), own, "viewer can read full owned event")
    case.get(f"/events/{foreign['eventId']}", actor="a-viewer", status=404, code="NOT_FOUND")
    case.get(f"/places/{f.b}", actor="a-operator", status=404, code="NOT_FOUND")
    case.equal(case.get(f"/events/{foreign['eventId']}", actor="ab-operator"), foreign, "B scope allows read")
    case.mutate("/issues", issue(item, f.a), actor="a-viewer", status=403, code="FORBIDDEN")
    case.mutate("/issues", issue(item, f.a), actor="a-operator")
    loan_id = f.id("loan", 0)
    loan_event = case.mutate("/loans", checkout(hidden, f.b, f.members[0], loan_id))["eventId"]
    case.get(f"/loans/{loan_event}", actor="a-operator", status=404, code="NOT_FOUND")
    case.mutate("/settlements", settle(loan_id, f.members[0], f.a), actor="a-operator",
                status=404, code="NOT_FOUND")
    lot_item = f.item(2, tracking="lot")
    lot = f.lot(lot_item, 0)
    serial_item = f.item(3, tracking="serial")
    units = [f.unit(serial_item, n) for n in range(2)]
    case.mutate("/receipts", receipt(lot_item, f.a, "3", lot=lot))
    for unit in units:
        case.mutate("/receipts", receipt(serial_item, f.a, unit=unit))
    mixed = move(lot_item, f.a, f.b, "2", lot=lot)
    for unit in units:
        mixed["lines"] += move(serial_item, f.a, f.b, unit=unit)["lines"]
    case.mutate("/transfers", mixed, actor="a-operator", status=404, code="NOT_FOUND")
    transferred = case.mutate("/transfers", mixed, actor="ab-operator")
    case.get(f"/events/{transferred['eventId']}", actor="a-viewer", status=404, code="NOT_FOUND")
    case.equal(case.get(f"/events/{transferred['eventId']}", actor="ab-operator"), transferred,
               "whole mixed-scope event")
    expect_balance(case, lot_item, f.a, "1", actor="a-viewer")
    expect_balance(case, lot_item, f.b, "2")
    rows = case.get("/holdings", actor="a-viewer")["rows"]
    case.check(all(row["placeId"] != f.b for row in rows), "authorization before pagination")
    page = case.get("/holdings", actor="ab-operator", limit=1)
    for bad in (page["nextCursor"] + "A", cursor("00000000-0000-4000-8000-000000000001", FILTER,
                                                [f.a, item, "fit", None, None, "1"])):
        case.get("/holdings", actor="ab-operator", status=422, code="INVALID_FIELD", field="/cursor", cursor=bad)
    case.get("/holdings", actor="a-viewer", status=422, code="INVALID_FIELD", field="/cursor",
             cursor=page["nextCursor"])
    case.get("/holdings", actor="ab-operator", status=422, code="INVALID_FIELD", field="/cursor",
             cursor=page["nextCursor"], itemId=item)


def scan_scope(case):
    f = case.fixture()
    plain_code = f"SYN-{f.name.upper()}-0"
    plain = f.item(code=plain_code)
    item_match = {"type": "item", "id": plain, "itemId": plain}
    case.mutate("/receipts", receipt(plain, f.b))
    case.equal(case.get("/scan", actor="a-viewer", code_query=plain_code), item_match,
               "global catalog allows a plain item stocked in B")
    case.get("/scan", actor="a-no-catalog", status=404, code="NOT_FOUND", code_query=plain_code)

    serial = f.item(1, tracking="serial")
    held = f.unit(serial, 0, manufacturer=plain_code)
    unused = f.unit(serial, 1)
    held_tag, unused_tag = (f"SYN-{f.name.upper()}-SET-{index}" for index in (0, 1))
    case.mutate("/receipts", receipt(serial, f.b, unit=held))
    case.get("/scan", actor="a-viewer", status=404, code="NOT_FOUND", code_query=held_tag)
    case.equal(case.get("/scan", actor="a-viewer", code_query=plain_code), item_match,
               "hidden tagged match does not count toward conflict")
    case.get("/scan", status=409, code="IDENTITY_CONFLICT", code_query=plain_code)
    case.equal(case.get("/scan", actor="a-viewer", code_query=unused_tag),
               {"type": "unit", "id": unused, "itemId": serial}, "unstocked tag follows catalog visibility")
    case.get("/scan", actor="a-no-catalog", status=404, code="NOT_FOUND", code_query=unused_tag)

    loan_id = f.id("loan", 0)
    case.mutate("/loans", checkout(serial, f.b, f.members[0], loan_id, unit=held))
    case.get("/scan", actor="a-viewer", status=404, code="NOT_FOUND", code_query=held_tag)
    case.equal(case.get("/scan", code_query=held_tag)["id"], held, "loan-origin reader can scan tag")
    case.mutate("/settlements", settle(loan_id, f.members[0], outcome="lost", unit=held))
    case.get("/scan", actor="a-viewer", status=404, code="NOT_FOUND", code_query=held_tag)
    case.equal(case.get("/scan", actor="ab-operator", code_query=held_tag),
               {"type": "unit", "id": held, "itemId": serial}, "last physical place authorizes terminal scan")


def time_and_history(case):
    f = case.fixture()
    item = f.item()
    t10, t14, t15, t17, t20 = [time_at(i) for i in (-50, -46, -45, -43, -40)]
    case.mutate("/receipts", receipt(item, f.a, "5", when=t10))
    case.mutate("/issues", issue(item, f.a, "2", when=t20))
    for cutoff, qty in zip((t14, t17, t20), ("5", "5", "3")):
        expect_balance(case, item, f.a, qty, asOf=cutoff)
    recorded, _, _ = case.db.core()
    case.mutate("/receipts", receipt(item, f.a, "3", when=t15))
    events, loans, _ = case.db.core()
    from .oracle import fold
    for cutoff, before, after in zip((t14, t17, t20), ("5", "5", "3"), ("5", "8", "6")):
        expect_balance(case, item, f.a, after, asOf=cutoff)
        saved = fold(reversed(events), loans, as_of=instant(cutoff), recorded_ids={e.id for e in recorded})
        case.equal(saved.stock[Key(f.a, item)], minor(before), "saved recorded snapshot independent of effective cutoff")
    case.mutate("/issues", issue(item, f.a, "6"))
    expect_balance(case, item, f.a, "0")
    case.equal(case.get("/holdings", itemId=item, placeId=f.a)["rows"], [], "current zero excluded")
    case.equal(case.get("/holdings", itemId=item, placeId=f.a, asOf=t20)["rows"][0]["qty"], "6",
               "retained-zero holding still present historically")
    case.mutate("/receipts", receipt(item, f.a, when=time_at(-1)), actor="a-operator",
                status=403, code="FORBIDDEN")
    for offset in ("-04:00", "-05:00"):
        explicit = f"2026-11-01T01:30:00{offset}"
        clock = "2026-11-01T07:00:00.000000Z"
        expected = "2026-11-01T05:30:00.000000Z" if offset == "-04:00" else "2026-11-01T06:30:00.000000Z"
        posted = case.mutate("/receipts", receipt(item, f.b, when=explicit), headers={"X-P3A-Clock": clock})
        case.posted(posted, kind="receipt", effective=expected, recorded=clock)
    posted = case.mutate("/receipts", receipt(item, f.a, when=time_at(5)))
    case.posted(posted, kind="receipt", effective=CLOCK)
    case.mutate("/receipts", receipt(item, f.a, when=time_at(5, microseconds=1)), status=422,
                code="INVALID_TIME")


def current_read_cutoff(case):
    f = case.fixture()
    item = f.item()
    position = f.stock_key(item)
    case.mutate("/receipts", receipt(item, f.a))
    recorded = time_at(2)
    posted = case.mutate("/receipts", receipt(item, f.a, "2"), headers={"X-P3A-Clock": recorded})
    case.posted(posted, kind="receipt", recorded=recorded, effective=recorded, effects=effects((position, "2")))

    for cutoff, qty in ((time_at(1), "1"), (recorded, "3")):
        headers = {"X-P3A-Clock": cutoff}
        implicit = case.get("/holdings", itemId=item, placeId=f.a, headers=headers)
        explicit = case.get("/holdings", itemId=item, placeId=f.a, asOf=cutoff, headers=headers)
        case.equal(implicit, explicit, f"current holdings use the server cutoff {cutoff}")
        case.equal([(Key.wire(row), row["qty"]) for row in implicit["rows"]],
                   [(Key.wire(position), qty)], f"exact holdings at server cutoff {cutoff}")
        case.equal(implicit["nextCursor"], None, "complete holdings at the server cutoff")
        current = expect_balance(case, item, f.a, qty, headers=headers)
        historical = expect_balance(case, item, f.a, qty, asOf=cutoff, headers=headers)
        case.equal(current, historical, f"current balance uses the server cutoff {cutoff}")


def prefixes(case):
    f = case.fixture()
    item = f.item(tracking="lot")
    l, m = [f.lot(item, i) for i in range(2)]
    case.mutate("/receipts", receipt(item, f.a, "5", lot=l, when=time_at(-50)))
    case.mutate("/receipts", receipt(item, f.a, "9", lot=m, when=time_at(-50)))
    case.mutate("/issues", issue(item, f.a, "4", lot=l, when=time_at(-40)))
    case.mutate("/receipts", receipt(item, f.a, "5", lot=l, when=time_at(-30)))
    case.mutate("/issues", issue(item, f.a, "2", lot=l, when=time_at(-45)), status=409,
                code="NEGATIVE_PREFIX")
    lines = [from_line(item, f.a, n, lot=l) for n in ("4", "3")]
    case.mutate("/issues", at(lines, purpose="distribution"), status=409, code="INSUFFICIENT_STOCK",
                field="/lines/1")
    case.mutate("/issues", issue(item, f.a, "2", lot=l))
    rows = case.get("/holdings", itemId=item, placeId=f.a)["rows"]
    case.equal({row["lotId"]: row["qty"] for row in rows}, {l: "4", m: "9"}, "exact lot prefixes")


def legacy(case):
    k, other = Key("A", "item"), Key("B", "item")
    t1, t2, t3, t4 = [instant(time_at(i)) for i in range(4)]
    rows = [LegacyRow(k, t1, t1, 1, 5, 5), LegacyRow(k, t2, t2, 20, 7, 7),
            LegacyRow(k, t3, t2, 30, 8, 8), LegacyRow(k, t3, t3, 3, 6, 6),
            LegacyRow(k, t3, t3, 4, 0, 0), LegacyRow(k, t3, t4, 40, 50, 50, True),
            LegacyRow(other, t1, t1, 1, 2, 2), LegacyRow(k, t4, t4, 5, 1, 1)]
    case.equal(legacy_balance(reversed(rows), t2), {k: 7, other: 2}, "positive legacy anchor")
    case.equal(legacy_balance(reversed(rows), t3), {k: 0, other: 2},
               "same-instant active rows use creation time then sequence and retain the winning zero")
    case.equal(legacy_balance(rows, t3), {k: 0, other: 2}, "legacy tie-break is independent of enumeration order")
    case.equal(legacy_balance(rows, t4), {k: 1, other: 2}, "movement after zero")
    case.check(sum(row.actual_delta for row in rows if row.key == k and not row.cancelled and row.effective <= t3)
               != legacy_balance(rows, t3)[k], "legacy actual quantities are not a fold")


def catalog_resources(case):
    f = case.fixture()
    item_id = f.id("item", 0)
    item = {"id": item_id, "code": "SYN-CATALOG-LOT", "aliases": ["SYN-CATALOG-OLD"],
            "name": "Synthetic catalog lot", "description": "", "baseUnit": "ea",
            "tracking": "lot", "isSet": False, "conversions": []}
    case.mutate("/items", item, actor="a-operator", status=403, code="FORBIDDEN")
    created = case.mutate("/items", item)
    case.equal(created, item | {"category": None, "variant": None, "compositionNote": None,
                                "retired": False, "version": 1}, "exact Item response wire defaults")
    lot_id = f.id("lot", 0)
    lot = {"id": lot_id, "itemId": item_id, "code": "SYN-LOT", "manufacturedOn": "2026-09-01",
           "precision": "month", "first": "2026-10-01", "last": "2026-10-31"}
    result = case.mutate("/lots", lot)
    case.equal(result, lot | {"sourceNote": None, "version": 1}, "exact Lot and typed date response")
    received = case.mutate("/receipts", receipt(item_id, f.a, "2", lot=lot_id, when=time_at(-5)))
    as_of = time_at(-4)
    row, = case.get("/holdings", itemId=item_id, asOf=as_of)["rows"]
    case.equal(row["expiry"], "uncertain", "original historical expiry estimate")
    revised = {key: value for key, value in lot.items() if key not in ("id", "itemId", "code")}
    revised |= {"expectedVersion": 1, "precision": "day", "first": "2026-10-14", "last": "2026-10-14"}
    verified = case.mutate(f"/lots/{lot_id}", revised, method="PUT", status=200)
    case.equal(verified["version"], 2, "lot edit published a new immutable revision")
    case.mutate(f"/lots/{lot_id}", revised, method="PUT", status=409, code="STALE_VERSION")
    row, = case.get("/holdings", itemId=item_id, asOf=as_of)["rows"]
    case.equal(row["expiry"], "expired", "historical read uses latest visible evidence at cutoff date")
    with case.db.snapshot():
        allocation = case.db.one("SELECT lot_revision FROM allocation WHERE event_id=%s", (received["eventId"],))
    case.equal(allocation["lot_revision"], 1, "original posting keeps its own lot revision")

    serial_item = f.item(1, tracking="serial")
    tracked = {"id": f.id("unit", 0), "itemId": serial_item, "assetTag": "SYN-CATALOG-SERIAL"}
    case.equal(case.mutate("/units/tracked", tracked), tracked | {"manufacturerSerial": None}, "Unit wire shape")
    case.mutate("/units/tracked", tracked | {"id": f.id("unit", 1)}, status=409, code="IDENTITY_CONFLICT")
    case.mutate("/receipts", receipt(serial_item, f.a, unit=tracked["id"]))
    case.equal(case.get("/scan", code_query=tracked["assetTag"]),
               {"type": "unit", "id": tracked["id"], "itemId": serial_item}, "exact tagged scan")


def closest_grant(case):
    from .setup import principal

    f = case.fixture(shelf=True)
    item = f.item()
    case.mutate("/receipts", receipt(item, f.a, "5"))
    case.mutate("/receipts", receipt(item, f.b, "7"))
    case.mutate("/receipts", receipt(item, f.c, "9"))
    actor = "a-viewer"
    grants = [
        {"name": "catalog_read", "placeId": None, "mode": "direct"},
        {"name": "read", "placeId": None, "mode": "direct"},
        {"name": "read", "placeId": f.temple_a, "mode": "deny"},
        {"name": "read", "placeId": f.a, "mode": "direct"},
    ]
    case.mutate("/admin/grants", {"accountId": principal(actor).id, "grants": grants}, method="PUT", status=200)
    visible = case.get("/holdings", itemId=item, actor=actor)
    case.equal({row["placeId"]: row["qty"] for row in visible["rows"]}, {f.a: "5", f.b: "7"},
               "closest explicit direct and inherited deny override global fallback")
    case.get(f"/places/{f.c}", actor=actor, status=404, code="NOT_FOUND")
    case.get(f"/places/{f.a}", actor=actor)
