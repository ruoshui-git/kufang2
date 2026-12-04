"""Count scope, chronology, tagged custody, and correction cases."""

from .commands import (checkout, confirm, correction, count_preview, effects, expect_balance, issue, move,
                       observation, receipt, settle, time_at)
from .setup import principal, prior_receipt
from .wire import decimal_input, decimal_text, digest, holding_order


def tally(case):
    f = case.fixture()
    blank, zero, match, outside = [f.item(i) for i in range(4)]
    for item, place, qty in ((blank, f.a, "5"), (zero, f.a, "4"), (match, f.a, "3"), (outside, f.b, "2")):
        case.mutate("/receipts", receipt(item, place, qty, when=time_at(-20)))
    z, w = f.stock_key(zero), f.stock_key(match)
    rows = [observation(z, "0"), observation(w, "3")]
    case.mutate("/counts", {"id": f.id("count", 0), "observations": [], "placeIds": [f.a]},
                status=422, code="INVALID_FIELD", field="/observations")
    review = count_preview(case, f.id("count", 1), [f.c, f.a], rows, when=time_at(-10))
    request_key = case.request_key()
    event = confirm(case, review, request_key=request_key)
    case.posted(event, kind="count", effective=time_at(-10), places=(f.a, f.c), effects=effects((z, "-4")))
    case.equal(confirm(case, review, request_key=request_key, replay=True), event, "confirmed count replay")
    for item, place, expected in ((blank, f.a, "5"), (zero, f.a, "0"), (match, f.a, "3"), (outside, f.b, "2")):
        expect_balance(case, item, place, expected)
    for place in (f.a, f.c):
        case.mutate("/receipts", receipt(blank, place, when=time_at(-11)), status=409, code="COUNT_BOUNDARY")
    case.mutate("/receipts", receipt(outside, f.b, when=time_at(-11)))
    case.mutate("/receipts", receipt(blank, f.a, when=time_at(-10)))
    denied = {"id": f.id("count", 2), "placeIds": [f.a], "observations": [observation(f.stock_key(
        outside, place=f.b), "1")]}
    case.mutate("/counts", denied, status=422, code="INVALID_FIELD", field="/observations/0/key/placeId")
    unknown = observation(f.stock_key(outside, place=f.id("unknown-place", 0)), "1")
    case.mutate("/counts", denied | {"observations": [observation(w, "3"), unknown]},
                status=422, code="INVALID_FIELD", field="/observations/1/key/placeId")
    case.mutate("/counts", denied | {"placeIds": ["malformed", f.a]},
                status=422, code="INVALID_FIELD", field="/observations/0/key/placeId")
    second = count_preview(case, f.id("count", 3), [f.a], [observation(w, "3")])
    case.posted(confirm(case, second), kind="count", places=(f.a,), effects=())
    expect_balance(case, zero, f.a, "0")


def boundary(case):
    f = case.fixture()
    item = f.item()
    opened = case.mutate("/receipts", receipt(item, f.a, "10", when=time_at(-50)))
    k = f.stock_key(item)
    review = count_preview(case, f.id("count", 0), [f.a], [observation(k, "14")], when=time_at(-40))
    case.posted(confirm(case, review), kind="count", effects=effects((k, "4")), effective=time_at(-40))
    case.mutate("/receipts", receipt(item, f.a, "4", when=time_at(-45)), status=409, code="COUNT_BOUNDARY")
    path = f"/events/{opened['eventId']}/corrections"
    case.mutate(path, correction("reverse"), status=409, code="COUNT_BOUNDARY")
    case.posted(case.mutate(path, correction("provenance")), kind="provenance", original=opened["eventId"], effects=())
    case.mutate("/receipts", receipt(item, f.a, "2", when=time_at(-35)))
    case.posted(case.mutate(path, correction("adjust", adjustments=[{"key": k, "delta": "-1"}])),
                kind="correction", original=opened["eventId"], effects=effects((k, "-1")))
    expect_balance(case, item, f.a, "15")


def count_correction_immutability(case):
    f = case.fixture()
    item = f.item()
    position = f.stock_key(item)
    case.mutate("/receipts", receipt(item, f.a, "2"))
    review = count_preview(case, f.id("count", 0), [f.a, f.b], [observation(position, "1")])
    count = case.posted(confirm(case, review), kind="count", places=(f.a, f.b), effects=effects((position, "-1")))
    path = f"/events/{count}/corrections"
    modes = (
        (correction("reverse"), "reverse", effects((position, "-1"))),
        (correction("adjust", adjustments=[{"key": position, "delta": "1"}]), "correction",
         effects((position, "1"))),
        (correction("provenance"), "provenance", ()),
    )
    for body, _, _ in modes:
        case.mutate(path, body, status=409, code="DEPENDENCY", field=None)

    actor = "ab-operator"
    actor_id = principal(actor).id
    for grant, status, code in (("read", 404, "NOT_FOUND"), ("correct", 403, "FORBIDDEN"),
                                ("count", 403, "FORBIDDEN")):
        case.seed.execute("INSERT INTO kufang.capability VALUES (%s,%s,%s,'deny')", (actor_id, grant, f.b))
        try:
            for body, _, _ in modes:
                case.mutate(path, body, actor=actor, status=status, code=code, field=None)
        finally:
            case.seed.execute("DELETE FROM kufang.capability WHERE account_id=%s AND name=%s AND place_id=%s",
                              (actor_id, grant, f.b))

    for body, kind, signed_legs in modes:
        received = case.mutate("/receipts", receipt(item, f.a))["eventId"]
        case.posted(case.mutate(f"/events/{received}/corrections", body, actor=actor),
                    kind=kind, original=received, places=(f.a,), effects=signed_legs)
    expect_balance(case, item, f.a, "4")
    case.reconcile()


def serial_count(case):
    f = case.fixture()
    item = f.item(tracking="serial")
    x, y, new = [f.unit(item, i) for i in range(3)]
    case.mutate("/receipts", receipt(item, f.a, unit=x))
    case.mutate("/receipts", receipt(item, f.c, unit=y))
    case.mutate("/receipts", receipt(item, f.b, unit=x), status=409, code=("IDENTITY_CONFLICT", "DEPENDENCY"))
    b = f.stock_key(item, place=f.b, unit=x)
    case.mutate("/counts", {"id": f.id("count", 0), "placeIds": [f.b], "observations": [observation(b, "1")]},
                status=409, code="DEPENDENCY", field="/observations/0")
    case.mutate("/transfers", move(item, f.a, f.b, unit=x))
    case.mutate("/counts", {"id": f.id("count", 6), "placeIds": [f.b],
                            "observations": [observation(b | {"condition": "damaged"}, "1"),
                                             observation(b, "0")]},
                status=409, code="DEPENDENCY", field="/observations/0")
    review = count_preview(case, f.id("count", 1), [f.b], [observation(b, "1")])
    case.posted(confirm(case, review), kind="count", effects=(), places=(f.b,))
    bad = f.stock_key(item, place=f.b, unit=y)
    case.mutate("/counts", {"id": f.id("count", 2), "placeIds": [f.b],
                            "observations": [observation(b, "0"), observation(bad, "1")]},
                status=409, code="DEPENDENCY", field="/observations/1")
    a = f.stock_key(item, place=f.a, unit=x)
    relocation = sorted([observation(b, "0"), observation(a, "1")],
                        key=lambda row: holding_order(row["key"]), reverse=True)
    offender = next(index for index, row in enumerate(relocation) if row["key"] == a)
    case.mutate("/counts", {"id": f.id("count", 4), "placeIds": [f.a, f.b], "observations": relocation},
                status=409, code="DEPENDENCY", field=f"/observations/{offender}")
    new_key = f.stock_key(item, place=f.b, unit=new)
    review = count_preview(case, f.id("count", 3), [f.b], [observation(new_key, "1")])
    case.posted(confirm(case, review), kind="count", effects=effects((new_key, "1")))
    expect_balance(case, item, f.b, "2")
    zero = count_preview(case, f.id("count", 5), [f.b], [observation(b, "0")])
    case.posted(confirm(case, zero), kind="count", effects=effects((b, "-1")))
    expect_balance(case, item, f.b, "1")


def confirm_custody_conflict(case):
    f = case.fixture()
    item = f.item(tracking="serial")
    unit = f.unit(item, 0)
    selected = f.stock_key(item, unit=unit)
    review = count_preview(case, f.id("count", 0), [f.a], [observation(selected, "1")])
    case.posted(case.mutate("/receipts", receipt(item, f.b, unit=unit)), kind="receipt",
                effects=effects((selected | {"placeId": f.b}, "1")))
    with case.db.snapshot():
        revisions = case.db.one("""
            SELECT s.place_revision AS reviewed,p.revision AS current
            FROM count_scope s JOIN place p ON p.id=s.place_id
            WHERE s.count_id=%s AND s.place_id=%s
        """, (review["id"], f.a))
    case.equal(revisions["current"], revisions["reviewed"], "unselected receipt leaves selected revision current")
    confirm(case, review, status=409, code="DEPENDENCY")
    with case.db.snapshot():
        session = case.db.one("SELECT event_id,review_digest FROM count_session WHERE id=%s", (review["id"],))
    case.equal(session, {"event_id": None, "review_digest": review["reviewDigest"]},
               "custody collision leaves the original review pending")
    case.mutate("/transfers", move(item, f.b, f.a, unit=unit))
    fresh = count_preview(case, f.id("count", 1), [f.a], [observation(selected, "1")])
    case.posted(confirm(case, fresh), kind="count", effects=(), places=(f.a,))
    expect_balance(case, item, f.a, "1")


def recovery_body(unit, source, to, *, state="on_loan", loan=None, condition="fit", when=None):
    return {"unitId": unit, "sourceEventId": source, "loanAllocationId": loan, "fromState": state,
            "to": to, "condition": condition, "reason": "Synthetic custody discovery", "effectiveAt": when}


def recovery_unit_visibility(case):
    f = case.fixture()
    item = f.item(tracking="serial")
    checked_out, unrelated = [f.unit(item, i) for i in range(2)]
    loan = f.id("loan", 0)
    case.mutate("/receipts", receipt(item, f.a, unit=checked_out))
    case.mutate("/receipts", receipt(item, f.b, unit=unrelated))
    source = case.mutate("/loans", checkout(item, f.a, f.members[0], loan, unit=checked_out))
    event_id = source["eventId"]

    restricted, broad = "a-operator", "ab-operator"
    case.equal(case.get(f"/events/{event_id}", actor=restricted), source, "source is visible to the A-only actor")
    # Both actors have catalog access. Only the broader actor can read the other unit's custody in B.
    route = "/custody-recoveries"
    body = recovery_body(checked_out, event_id, f.c, loan=loan)
    wrong_unit = body | {"unitId": unrelated}
    case.mutate(route, wrong_unit, actor=restricted, status=404, code="NOT_FOUND", field=None)
    case.mutate(route, wrong_unit, actor=broad, status=409, code="DEPENDENCY", field=None)
    recovered = case.posted(case.mutate(route, body, actor=restricted), kind="custody_recovery",
                            original=event_id, places=(f.a, f.c),
                            effects=effects((f.stock_key(item, place=f.c, unit=checked_out), "1")))
    with case.db.snapshot():
        loan_effects = case.db.rows(
            "SELECT loan_allocation_id::text AS allocation, outcome, qty FROM loan_delta WHERE event_id=%s",
            (recovered,),
        )
    case.equal(loan_effects, [{"allocation": loan, "outcome": "recovered_by_staff", "qty": -1}],
               "valid recovery closes the source allocation")


def recovery(case, *, lost):
    f = case.fixture()
    item = f.item(tracking="serial")
    x, y, z = [f.unit(item, i) for i in range(3)]
    loan = f.id("loan", 0)
    received = case.mutate("/receipts", receipt(item, f.a, when=time_at(-15), unit=x))
    checked = case.mutate("/loans", checkout(item, f.a, f.members[0], loan, unit=x, when=time_at(-14)))
    wrong_loan = f.id("loan", 1)
    case.mutate("/receipts", receipt(item, f.c, when=time_at(-15), unit=z))
    case.mutate("/loans", checkout(item, f.c, f.members[0], wrong_loan, unit=z, when=time_at(-14)))
    if lost:
        source = case.mutate("/settlements", settle(loan, f.members[0], unit=x, outcome="lost",
                                                  when=time_at(-13)))["eventId"]
    else:
        source = checked["eventId"]
    other = f.item(1)
    for index, place in enumerate((f.a, f.b)):
        review = count_preview(case, f.id("count", index), [place],
                               [observation(f.stock_key(other, place=place), "0")], when=time_at(-10 + index))
        confirm(case, review)
    tracked = f.stock_key(item, unit=x, place=f.b)
    case.mutate("/counts", {"id": f.id("count", 2), "placeIds": [f.b],
                            "observations": [observation(tracked, "1")]},
                status=409, code="DEPENDENCY", field="/observations/0")
    body = recovery_body(x, source, f.b, state="lost" if lost else "on_loan", loan=loan,
                         condition="damaged" if lost else "fit")
    route = "/custody-recoveries"
    for changes in ({"unitId": y}, {"loanAllocationId": wrong_loan}, {"sourceEventId": received["eventId"]}):
        case.mutate(route, body | changes, status=409, code="DEPENDENCY")
    for changes in ({"unitId": f.id("unit", 99)}, {"loanAllocationId": f.id("loan", 99)},
                    {"sourceEventId": "9223372036854775807"}):
        case.mutate(route, body | changes, status=404, code="NOT_FOUND")
    case.mutate(route, body, actor="a-operator", status=404, code="NOT_FOUND")
    case.mutate(route, body | {"to": f.c}, actor="no-recovery", status=403, code="FORBIDDEN")
    for when in (time_at(-11), time_at(-10)):
        case.mutate(route, body | {"effectiveAt": when}, status=409, code="COUNT_BOUNDARY")
    if lost:
        before_losses = case.get("/losses", placeId=f.a)
        case.equal(len(before_losses["rows"]), 1, "one loss prior to discovery")
    expect_balance(case, item, f.a, "0", outstanding="0" if lost else "1")
    expect_balance(case, item, f.b, "0")
    request_key = case.request_key()
    result = case.mutate(route, body, request_key=request_key)
    condition = body["condition"]
    id_ = case.posted(result, kind="custody_recovery", original=source, places=(f.a, f.b),
                      effects=effects((tracked | {"condition": condition}, "1")))
    with case.db.snapshot():
        custody = case.db.one("SELECT * FROM custody_recovery WHERE event_id=%s", (id_,))
        legs = case.db.rows("SELECT outcome,qty FROM loan_delta WHERE event_id=%s", (id_,))
    case.equal((str(custody["tracked_unit_id"]), str(custody["loan_allocation_id"]),
                str(custody["origin_id"]), str(custody["destination_id"]), custody["from_state"]),
               (x, loan, f.a, f.b, body["fromState"]), "exact recovery source and receiving custody")
    case.equal(legs, [] if lost else [{"outcome": "recovered_by_staff", "qty": -1}], "exact recovery loan effect")
    case.equal(case.mutate(route, body, request_key=request_key, replay=True), result, "authorized recovery replay")
    case.mutate(route, body, status=409, code="DEPENDENCY")
    expect_balance(case, item, f.a, "0")
    expect_balance(case, item, f.b, "0" if lost else "1", damaged="1" if lost else "0")
    if lost:
        case.equal(case.get("/losses", placeId=f.a), before_losses, "discovery preserves exact loss row")
        case.equal(case.get(f"/events/{source}")["eventId"], source, "loss event retained")
        case.mutate("/receipts", receipt(item, f.a, unit=y))
        loss = case.mutate("/issues", issue(item, f.a, unit=y, purpose="loss"))["eventId"]
        physical = case.posted(case.mutate(route, recovery_body(y, loss, f.b, state="lost")),
                               kind="custody_recovery", original=loss, places=(f.a, f.b),
                               effects=effects((f.stock_key(item, place=f.b, unit=y), "1")))
        with case.db.snapshot():
            physical_source = case.db.one("""
                SELECT source_event_id,loan_allocation_id,from_state FROM custody_recovery WHERE event_id=%s
            """, (physical,))
        case.equal(physical_source, {"source_event_id": int(loss), "loan_allocation_id": None, "from_state": "lost"},
                   "physical recovery references the loss and no allocation")
        case.equal(case.db.event_counts(physical)["loan"], 0, "physical loss recovery has no loan effect")
        rows = case.get("/losses", placeId=f.a)["rows"]
        case.equal([(row["kind"], row["unitId"]) for row in rows], [("loan", x), ("physical", y)],
                   "physical and loan losses retain trace")
    else:
        inverse = case.mutate(f"/events/{id_}/corrections", correction("reverse"))
        expect_balance(case, item, f.a, "0", outstanding="1")
        case.mutate(route, body | {"sourceEventId": inverse["eventId"]})
        expect_balance(case, item, f.b, "1")
        hidden_loan = f.id("loan", 2)
        case.mutate("/receipts", receipt(item, f.b, unit=y))
        hidden_source = case.mutate("/loans", checkout(item, f.b, f.members[0], hidden_loan, unit=y))["eventId"]
        hidden_body = recovery_body(y, hidden_source, f.a, loan=hidden_loan)
        case.mutate(route, hidden_body, actor="a-operator", status=404, code="NOT_FOUND")
        case.posted(case.mutate(route, hidden_body, actor="ab-operator"), kind="custody_recovery",
                    original=hidden_source, places=(f.a, f.b), effects=effects((f.stock_key(item, unit=y), "1")))


def rediscovery_after_reversal(case):
    f = case.fixture()
    item, count_item = f.item(tracking="serial"), f.item(1)
    unit = f.unit(item, 0)
    b, c = (f.stock_key(item, place=place, unit=unit) for place in (f.b, f.c))
    route = "/custody-recoveries"
    case.mutate("/receipts", receipt(item, f.a, unit=unit, when=time_at(-20)))
    loss = case.mutate("/issues", issue(item, f.a, unit=unit, purpose="loss", when=time_at(-19)))["eventId"]
    first = case.posted(case.mutate(route, recovery_body(unit, loss, f.b, state="lost", when=time_at(-18))),
                        kind="custody_recovery", original=loss, places=(f.a, f.b),
                        effective=time_at(-18), effects=effects((b, "1")))
    undo = case.posted(case.mutate(f"/events/{first}/corrections", correction("reverse", time_at(-17))),
                       kind="reverse", original=first, places=(f.a, f.b),
                       effective=time_at(-17), effects=effects((b, "-1")))
    case.equal(case.get("/holdings", unitId=unit)["rows"], [], "reversal restored terminal custody")
    losses = case.get("/losses", placeId=f.a)
    case.equal([(row["eventId"], row["unitId"], row["kind"]) for row in losses["rows"]],
               [(loss, unit, "physical")], "the original loss remains recorded at A")

    actor = "ab-operator"
    actor_id = principal(actor).id
    body = recovery_body(unit, undo, f.c, state="lost", when=time_at(-16))
    # Keep the correction readable at A and B when isolating recovery capability.
    for place in (f.a, f.c):
        for name, status, code in (("recover_custody", 403, "FORBIDDEN"), ("read", 404, "NOT_FOUND")):
            case.seed.execute("INSERT INTO kufang.capability VALUES (%s,%s,%s,'deny')", (actor_id, name, place))
            try:
                case.mutate(route, body, actor=actor, status=status, code=code, field=None)
            finally:
                case.seed.execute("DELETE FROM kufang.capability WHERE account_id=%s AND name=%s AND place_id=%s",
                                  (actor_id, name, place))

    def count_at(index, place, minute):
        when = time_at(minute)
        review = count_preview(case, f.id("count", index), [place],
                               [observation(f.stock_key(count_item, place=place), "0")], when=when)
        case.posted(confirm(case, review), kind="count", effects=(), effective=when, places=(place,))

    count_at(0, f.a, -15)
    case.mutate(route, body, actor=actor, status=409, code="COUNT_BOUNDARY", field=None)
    count_at(1, f.c, -13)
    case.mutate(route, body | {"effectiveAt": time_at(-14)}, actor=actor,
                status=409, code="COUNT_BOUNDARY", field=None)
    count_at(2, f.b, -10)
    case.seed.execute("INSERT INTO kufang.capability VALUES (%s,'recover_custody',%s,'deny')", (actor_id, f.b))
    try:
        when = time_at(-12)
        posted = case.mutate(route, body | {"effectiveAt": when}, actor=actor, status=201)
    finally:
        case.seed.execute("""DELETE FROM kufang.capability
                             WHERE account_id=%s AND name='recover_custody' AND place_id=%s""", (actor_id, f.b))
    event = case.posted(posted, kind="custody_recovery", original=undo, places=(f.a, f.c),
                        effective=when, effects=effects((c, "1")), loans=[])
    case.equal(case.db.event_scope(event), sorted((f.a, f.c)), "durable rediscovery scope is exactly A and C")
    case.equal(case.db.event_counts(event)["loan"], 0, "physical rediscovery posts no loan effect")
    case.equal(case.get("/losses", placeId=f.a), losses, "rediscovery leaves the original physical loss intact")
    expect_balance(case, item, f.a, "0")
    expect_balance(case, item, f.b, "0")
    expect_balance(case, item, f.c, "1")
    case.reconcile()


def opening_evidence(case, event_id, revision, before, target):
    with case.db.snapshot():
        stored = case.db.one("SELECT basis_revision,before_rows,target_rows FROM opening_revision WHERE event_id=%s",
                             (event_id,))
    case.equal(stored["basis_revision"], revision, "immutable opening basis revision")
    hashes = {}
    for side, fixture_rows in (("before", before), ("target", target)):
        expected = [{"key": key, "qty": decimal_text(qty)} for key, value in fixture_rows
                    if (qty := decimal_input(value)) > 0]
        expected.sort(key=lambda row: holding_order(row["key"]))
        actual = stored[f"{side}_rows"]
        case.equal(actual, expected, f"D-025 {side} rows")
        hashes[side] = digest(actual)
        case.equal(hashes[side], digest(expected), f"D-025 {side} SHA-256")
    case.result.opening_evidence.append({"revision": revision, **hashes})


def open_replacement(case):
    f = case.fixture(live=False, same_room=True)
    item = f.item(tracking="serial")
    plain = f.stock_key(f.item(1), place=f.a)
    x = f.unit(item, 0)
    old_key, new_key = [f.stock_key(item, unit=x, place=place) for place in (f.a, f.b)]
    case.mutate(f"/rooms/{f.room_a}/go-live", {"expectedRevision": 0}, status=409,
                code=("ROOM_PHASE", "DEPENDENCY"))
    case.mutate("/receipts", receipt(item, f.a, unit=x), status=409, code="ROOM_PHASE")
    case.mutate("/openings/replace", {"roomId": f.room_a, "expectedRevision": 2, "targets": []},
                status=409, code="STALE_VERSION")
    old_rows = [(old_key, "1"), (plain, "2")]
    new_rows = [(old_key, "0"), (new_key, "1.000"), (plain, "2")]
    first_targets = [{"key": key, "qty": qty} for key, qty in sorted(
        old_rows, key=lambda row: holding_order(row[0]), reverse=True)]
    first = {"roomId": f.room_a, "expectedRevision": 0, "targets": first_targets}
    request_key = case.request_key()
    opening = case.mutate("/openings/replace", first, request_key=request_key)
    case.effects(opening["eventId"], effects(*old_rows))
    opening_evidence(case, opening["eventId"], 0, [], old_rows)
    changed = first | {"targets": [target | {"qty": "3"} if target["key"] == plain else target
                                   for target in first_targets]}
    case.mutate("/openings/replace", changed, request_key=request_key, status=409, code="KEY_CONFLICT")
    case.equal(case.mutate("/openings/replace", first, request_key=request_key, replay=True), opening,
               "original opening remains replayable after a targets-only conflict")
    second = {"roomId": f.room_a, "expectedRevision": 1,
              "targets": [{"key": key, "qty": qty} for key, qty in new_rows]}
    next_opening = case.mutate("/openings/replace", second)
    case.effects(next_opening["eventId"], effects((old_key, "-1"), (new_key, "1")))
    opening_evidence(case, next_opening["eventId"], 1, old_rows, new_rows)
    empty = {"roomId": f.room_a, "expectedRevision": 2, "targets": []}
    removed = case.mutate("/openings/replace", empty)
    case.effects(removed["eventId"], effects((new_key, "-1"), (plain, "-2")))
    opening_evidence(case, removed["eventId"], 2, new_rows, [])
    restored = case.mutate("/openings/replace", second | {"expectedRevision": 3})
    case.effects(restored["eventId"], effects((new_key, "1"), (plain, "2")))
    opening_evidence(case, restored["eventId"], 3, [], new_rows)
    live = case.mutate(f"/rooms/{f.room_a}/go-live", {"expectedRevision": 4}, status=200)
    case.equal(live["phase"], "live", "room closed permanently")
    case.mutate("/openings/replace", empty | {"expectedRevision": live["revision"]}, status=409, code="ROOM_PHASE")
    expect_balance(case, item, f.b, "1")

    # The first opening had stock effects only at A, but its scope also covered the empty shelf B.
    scope = sorted((f.a, f.b))
    source = opening["eventId"]
    case.equal(case.db.event_scope(source), scope, "opening scope includes both covered shelves")
    posted = case.mutate(f"/events/{source}/corrections", correction("provenance"))
    provenance = case.posted(posted, kind="provenance", original=source, places=scope, effects=(), loans=[])
    case.equal(case.db.event_scope(provenance), scope, "provenance preserves both covered shelves")
    case.equal(case.db.event_counts(provenance)["loan"], 0, "opening provenance has no loan effect")


def empty_opening_provenance(case):
    f = case.fixture(live=False)
    hidden = f.id("room", 1)
    f.room(hidden, f.temple_b, False)
    correct_only = "a-no-catalog"
    case.seed.execute("INSERT INTO kufang.capability VALUES (%s,'correct',%s,'direct')",
                      (principal(correct_only).id, f.a))
    for room, visible in ((f.a, True), (hidden, False)):
        opening = case.mutate("/openings/replace", {"roomId": room, "expectedRevision": 0, "targets": []})
        event_id = opening["eventId"]
        opening_evidence(case, event_id, 0, [], [])
        case.mutate(f"/rooms/{room}/go-live", {"expectedRevision": 1}, status=200)
        path = f"/events/{event_id}/corrections"
        if visible:
            case.mutate(path, correction("provenance"), actor="a-viewer", status=403, code="FORBIDDEN")
            allowed = correct_only
        else:
            case.mutate(path, correction("provenance"), actor="a-operator", status=404, code="NOT_FOUND")
            allowed = "ab-operator"
        provenance = case.posted(case.mutate(path, correction("provenance"), actor=allowed),
                                 kind="provenance", original=event_id, places=(room,), effects=())
        case.equal(case.db.event_counts(provenance)["loan"], 0, "empty opening provenance has no loan effect")


def nonstorable_opening_provenance(case):
    f = case.fixture()
    room = f.id("room", 1)
    # This room has no children, so the opening covers no physical places.
    f.room(room, f.temple_b, False, storable=False)
    hidden_actor, writer = "a-operator", "ab-operator"
    case.seed.execute(
        "INSERT INTO kufang.capability VALUES (%s,'correct',%s,'direct'), (%s,'correct',%s,'deny')",
        (principal(hidden_actor).id, room, principal(writer).id, room),
    )

    opening = case.mutate("/openings/replace", {"roomId": room, "expectedRevision": 0, "targets": []})
    source = opening["eventId"]
    opening_evidence(case, source, 0, [], [])
    case.effects(source, ())
    case.equal(case.db.event_scope(source), [room], "opening without storable places records its room scope")
    live = case.mutate(f"/rooms/{room}/go-live", {"expectedRevision": opening["revision"]}, status=200)
    case.equal(live["phase"], "live", "nonstorable room is live before provenance")

    path = f"/events/{source}/corrections"
    body = correction("provenance")
    case.mutate(path, body, actor=hidden_actor, status=404, code="NOT_FOUND")
    # The room-level deny wins over the writer's seeded global direct correct grant.
    case.mutate(path, body, actor=writer, status=403, code="FORBIDDEN")
    case.seed.execute(
        "UPDATE kufang.capability SET mode='direct' WHERE account_id=%s AND name='correct' AND place_id=%s",
        (principal(writer).id, room),
    )

    posted = case.mutate(path, body, actor=writer)
    provenance = case.posted(posted, kind="provenance", original=source, places=(room,), effects=(), loans=[])
    case.equal(case.db.event_scope(provenance), [room], "provenance records the opening's room scope")
    case.equal(case.db.event_counts(provenance)["loan"], 0, "empty opening provenance has no loan effect")
    with case.db.snapshot():
        event = case.db.one("SELECT kind,original_id FROM event WHERE id=%s", (provenance,))
    case.equal(event, {"kind": "provenance", "original_id": int(source)}, "durable provenance links to the opening")

    path = f"/events/{provenance}"
    case.equal(case.get(path, actor="approver"), posted, "reader can retrieve the provenance")
    case.get(path, actor=hidden_actor, status=404, code="NOT_FOUND")


def active_opening_history(case):
    f = case.fixture(live=False)
    item = f.item()
    prior_receipt(case.seed, f.a, item, 4, time_at(-30))
    case.mutate("/openings/replace", {"roomId": f.a, "expectedRevision": 0, "targets": []},
                status=409, code=("ROOM_PHASE", "DEPENDENCY", "REFERENCE_IN_USE"))
    case.equal([row["qty"] for row in case.db.item_rows(f.a, item)], [4],
               "commissioning replacement leaves legacy active history intact")


def count_clock(case):
    f = case.fixture()
    item = f.item()
    k = f.stock_key(item)
    # The server-assigned observation is historical by confirmation, but was not explicitly backdated.
    actor = "a-operator"
    case.mutate("/receipts", receipt(item, f.a, "1"))
    body = {"id": f.id("count", 0), "placeIds": [f.a], "observedAt": time_at(-1),
            "observations": [observation(k, "1")]}
    case.mutate("/counts", body, actor=actor, status=403, code="FORBIDDEN")
    clamped = count_preview(case, f.id("count", 1), [f.a], [observation(k, "1")], when=time_at(5), actor=actor)
    posted = confirm(case, clamped, actor=actor, headers={"X-P3A-Clock": time_at(1)})
    case.posted(posted, kind="count", effective=time_at(), recorded=time_at(1), effects=(), places=(f.a,))
