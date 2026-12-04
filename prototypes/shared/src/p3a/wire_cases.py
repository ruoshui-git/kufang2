"""Transport, scalar, grant and binding controls through HTTP."""

from .commands import checkout, receipt, time_at
from .setup import principal
from .wire import CLOCK, request_digest


def requests(case):
    f = case.fixture()
    item = f.item(base="lb")
    subject = receipt(item, f.a, "2.0100", base="lb")
    invalid_bodies = [
        (b'{"lines":[],"lines":[]}', 400, "BAD_JSON", None),
        (b'{"note":"\\ud800"}', 400, "BAD_JSON", None),
        (b'{"note":"\xff"}', 400, "BAD_JSON", None),
        (subject | {"extra/field~": True}, 422, "INVALID_FIELD", "/extra~1field~0"),
    ]
    for body, status, code, field in invalid_bodies:
        case.mutate("/receipts", body, status=status, code=code, field=field)
    case.mutate("/receipts", subject, actor=None, status=401, code="UNAUTHENTICATED")
    case.mutate("/receipts", subject, actor="disabled", status=401, code="UNAUTHENTICATED")
    case.mutate("/receipts", subject, headers={"X-CSRF-Token": "invalid"}, status=403, code="CSRF")
    case.mutate("/receipts", subject, headers={"Content-Type": "text/plain"},
                status=415, code="UNSUPPORTED_MEDIA")
    for qty in ("01", "1e0", ".5", "0.0000001", "1000000000000000", 1.0):
        body = receipt(item, f.a, base="lb")
        body["lines"][0]["qty"] = qty
        body["lines"][0]["itemId"] = f.id("missing", 0)
        case.mutate("/receipts", body, status=422, code="INVALID_FIELD", field="/lines/0/qty")
    for value in ("2026-10-15t16:00:00Z", "2026-10-15T16:00:00-00:00", "2026-02-29T16:00:00Z",
                  "2026-10-15T16:00:00.0000001Z", "2026-10-15T16:00:60Z",
                  "0001-01-01T00:00:00+14:00", "2026-10-15T16:00:00+14:01"):
        case.mutate("/receipts", subject | {"effectiveAt": value}, status=422, code="INVALID_FIELD",
                    field="/effectiveAt")
    key = case.request_key()
    posted = case.mutate("/receipts", subject, request_key=key)
    mod = receipt(item, f.a, "2.01", base="lb") | {
        "note": None, "donorId": None, "replacesCorrectionId": None, "declared": None, "evidence": []
    }
    mod["lines"][0]["allocations"][0]["damageFrom"] = []
    case.equal(case.mutate("/receipts", mod, request_key=key, replay=True), posted, "exact decimal replay")
    case.equal(case.db.receipt(principal("admin").id, key, "POST /receipts")["digest"],
               request_digest("POST /receipts", mod), "independent actual receipt digest")
    targets = case.db.receipt(principal("admin").id, key, "POST /receipts")["targets"]
    case.equal(targets, {"itemIds": [item], "placeIds": [f.a], "uploadIds": [], "attachmentIds": [],
                         "resources": []}, "immutable read targets")
    loan_id = f.id("loan", 0)
    issue = checkout(item, f.a, f.members[0], loan_id, qty="1", base="lb", due="2026-02-29")
    case.mutate("/loans", issue, status=422, code="INVALID_FIELD", field="/dueOn")
    issue["dueOn"] = "2028-02-29"
    loan = case.mutate("/loans", issue)
    case.equal(case.get(f"/loans/{loan['eventId']}")["dueOn"], "2028-02-29", "civil date on HTTP")
    with case.db.snapshot():
        bound = case.db.one("SELECT due_on FROM loan WHERE checkout_id=%s", (loan["eventId"],))
    case.equal(str(bound["due_on"]), "2028-02-29", "civil date PostgreSQL binding")
    clock = time_at(120)
    before_clock = time_at(119, microseconds=654321)
    result = case.mutate("/receipts", subject | {"effectiveAt": before_clock}, headers={"X-P3A-Clock": clock})
    case.posted(result, kind="receipt", effective=before_clock, recorded=clock)
    case.equal(posted["recordedAt"], CLOCK, "test clock exact six-digit UTC wire instant")


def nul_and_same_place(case):
    from .commands import at, condition_move, effects, from_line, move

    f = case.fixture()
    item = f.item()
    subject = receipt(item, f.a, "3")
    key = case.request_key()
    case.mutate("/receipts", subject | {"note": "left\x00right"}, request_key=key,
                status=422, code="INVALID_FIELD", field="/note")
    line = subject["lines"][0]
    case.mutate("/receipts", subject | {"lines": [line | {"entryUnit": "e\x00a"}]}, request_key=key,
                status=422, code="INVALID_FIELD", field="/lines/0/entryUnit")
    member = "bad/\x00~name"
    case.mutate("/receipts", subject | {member: True}, request_key=key,
                status=422, code="INVALID_FIELD", field="/bad~1\x00~0name")
    rows = [line.copy() for _ in range(11)]
    rows[2]["to"] = "bad\x00place"
    rows[10]["entryUnit"] = "e\x00a"
    case.mutate("/receipts", at(rows) | {"note": "\x00"}, request_key=key,
                status=422, code="INVALID_FIELD", field="/lines/2/to")
    case.get("/holdings", q="left\x00right", status=422, code="INVALID_FIELD", field="/q")
    case.equal(case.db.receipt(principal("admin").id, key, "POST /receipts"), None,
               "D-022 NUL denials did not claim request key")
    control = "synthetic\x01\t\r\ncontrol"
    received = case.mutate("/receipts", subject | {"note": control}, request_key=key)
    with case.db.snapshot():
        note = case.db.one("SELECT note FROM event WHERE id=%s", (received["eventId"],))["note"]
    case.equal(note, control, "other C0 controls survive JSON and PostgreSQL")

    key = case.request_key()
    same = move(item, f.a, f.a)
    case.mutate("/transfers", same, request_key=key, status=422, code="INVALID_FIELD", field="/lines/0/to")
    mixed = at([from_line(item, f.a, "1", to=f.b), from_line(item, f.a, "1", to=f.a)])
    case.mutate("/transfers", mixed, request_key=key, status=422, code="INVALID_FIELD", field="/lines/1/to")
    case.equal(case.db.receipt(principal("admin").id, key, "POST /transfers"), None,
               "D-022 same-place transfer did not claim request key")
    case.mutate("/receipts", receipt(item, f.b, "3"))
    zero_net = at([from_line(item, f.a, "1", to=f.b), from_line(item, f.b, "1", to=f.a)])
    transfer = case.mutate("/transfers", zero_net, request_key=key)
    a, b = f.stock_key(item), f.stock_key(item, place=f.b)
    case.posted(transfer, kind="transfer", effects=effects((a, "-1"), (b, "1"), (b, "-1"), (a, "1")))
    damaged = f.stock_key(item, condition="damaged")
    result = case.mutate("/damage", condition_move(item, f.a, f.a, "1"))
    case.posted(result, kind="damage", effects=effects((a, "-1"), (damaged, "1")))


def site_instant_floor(case):
    from .commands import confirm, count_preview, effects, expect_balance, observation
    from .wire import SITE_INSTANT_CEILING, SITE_INSTANT_FLOOR

    f = case.fixture(live_at=SITE_INSTANT_FLOOR)
    item = f.item()
    stock_key = f.stock_key(item)
    invalid = ("0001-01-01T04:56:01.999999Z", "0001-01-01T00:00:00-04:56")
    request_key = case.request_key()
    for when in invalid:
        case.mutate("/receipts", receipt(item, f.a, when=when), request_key=request_key,
                    status=422, code="INVALID_TIME", field="/effectiveAt")
    shape_conflict = receipt(f.id("missing", 0), f.a, when=invalid[0])
    shape_conflict["lines"][0]["qty"] = "01"
    case.mutate("/receipts", shape_conflict, request_key=request_key, status=422,
                code="INVALID_TIME", field="/effectiveAt")
    case.equal(case.db.receipt(principal("admin").id, request_key, "POST /receipts"), None,
               "invalid effectiveAt did not claim the receipt key")
    posted = case.mutate("/receipts", receipt(item, f.a, when=SITE_INSTANT_FLOOR), request_key=request_key)
    case.posted(posted, kind="receipt", effective=SITE_INSTANT_FLOOR, effects=effects((stock_key, "1")))
    case.equal(posted["businessDate"], "0001-01-01", "business date at the literal floor")
    expect_balance(case, item, f.a, "1", asOf=SITE_INSTANT_FLOOR)
    expect_balance(case, item, f.a, "1", asOf=SITE_INSTANT_CEILING)
    before = case.db.state_hash()
    for when in invalid:
        case.get("/balances", itemId=item, placeId=f.a, asOf=when, status=422, code="INVALID_TIME", field="/asOf")
        case.get("/holdings", asOf=when, status=422, code="INVALID_TIME", field="/asOf")
    case.equal(case.db.state_hash(), before, "invalid read cutoffs leave business state unchanged")

    observations = [observation(stock_key, "1")]
    count_id = f.id("count", 0)
    request_key = case.request_key()
    for when in invalid:
        body = {"id": count_id, "placeIds": [f.a], "observations": observations, "observedAt": when}
        case.mutate("/counts", body, request_key=request_key, status=422,
                    code="INVALID_TIME", field="/observedAt")
    case.equal(case.db.receipt(principal("admin").id, request_key, "POST /counts"), None,
               "invalid observedAt did not claim the preview key")
    review = count_preview(case, count_id, [f.a], observations, when=SITE_INSTANT_FLOOR)
    case.posted(confirm(case, review), kind="count", effective=SITE_INSTANT_FLOOR, effects=(), places=(f.a,))

    case.mutate("/receipts", receipt(f.id("missing", 0), f.a, when=SITE_INSTANT_CEILING),
                status=404, code="NOT_FOUND")
    case.mutate("/receipts", receipt(item, f.a, when=SITE_INSTANT_CEILING), status=422,
                code="INVALID_TIME", field="/effectiveAt")
