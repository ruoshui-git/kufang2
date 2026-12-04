"""Optimistic drafts, approval bases and queued posting against independent fixtures."""

from .commands import confirm, correction, count_preview, effects, expect_balance, issue, observation, receipt, time_at
from .p3b_auth import request_login, session, sign_in, token_bytes
from .p3b_support import FIXTURE_PASSWORD, account, grant, row, rows, set_grants, sha256, verify_receipt, worker_invariants
from .runner import Gates
from .setup import principal, prior_receipt
from .wire import CLOCK, digest, request_digest


def normalize_small_post(body):
    """Complete defaults for the deliberately small receipt and issue fixtures in this module."""
    core = {"effectiveAt": None, "note": None, "replacesCorrectionId": None}
    if "purpose" in body:
        defaults = {"confirmExpired": False}
    else:
        defaults = {}
        core.update({"declared": None, "donorId": None})
        body = body | {"evidence": sorted(body.get("evidence", []), key=lambda entry: entry["uploadId"])}
    return core | body | {"lines": [
        defaults | line | {"allocations": [{"damageFrom": []} | value for value in line["allocations"]]}
        for line in body["lines"]
    ]}


def create_draft(case, fixture, item, *, kind="receipt", actor="admin", qty="2",
                 index=0, headers=None, place=None, evidence=None):
    place = place or fixture.a
    body = (receipt if kind == "receipt" else issue)(item, place, qty)
    if evidence is not None:
        body["evidence"] = evidence
    draft_id = fixture.id("draft", index)
    key = case.request_key()
    path = f"/drafts/{draft_id}"
    result = case.mutate("/drafts", {"id": draft_id, "kind": kind, "input": body}, actor=actor,
                         headers=headers, request_key=key)
    expected = {"id": draft_id, "kind": kind, "input": normalize_small_post(body), "version": 1, "status": "draft"}
    case.equal(result, expected, "normalized saved draft")
    actor_id = principal(actor).id if actor else case.get("/session", actor=None, headers=headers)["accountId"]
    verify_receipt(case, actor_id, key, "POST /drafts", 201, result, request_digest(
        "POST /drafts", {"id": draft_id, "kind": kind, "input": expected["input"]}))
    case.equal(case.get(path, actor=actor, headers=headers), expected | {"eventId": None}, "owner draft read")
    return path, expected


def draft_visibility(case):
    f = case.fixture()
    operator = f.actor("operator", "read", "receipt", "issue")
    viewer = f.actor("viewer", "read")
    item = f.item()
    path, _ = create_draft(case, f, item, place=f.b)
    own_path, own = create_draft(case, f, item, actor=operator, index=1)
    for hidden_path, intruder in ((path, operator), (own_path, "admin")):
        case.get(hidden_path, actor=intruder, status=404, code="NOT_FOUND")
        for method, endpoint, body in (
            ("PUT", hidden_path, {"expectedVersion": 1, "input": receipt(item, f.a)}),
            ("DELETE", hidden_path, {"expectedVersion": 1}),
            ("POST", hidden_path + "/confirm", {"expectedVersion": 1}),
            ("POST", hidden_path + "/queue", {"expectedVersion": 1}),
        ):
            case.mutate(endpoint, body, method=method, actor=intruder, status=404, code="NOT_FOUND")
    case.mutate(own_path, {"expectedVersion": 1, "input": receipt(item, f.b)}, method="PUT",
                actor=operator, status=404, code="NOT_FOUND")
    case.mutate("/drafts", {"id": f.id("draft", 2), "kind": "receipt", "input": receipt(item, f.a)},
                actor=viewer, status=403, code="FORBIDDEN")
    case.mutate(own_path, {"expectedVersion": 1, "input": receipt(item, f.a, "not a quantity")},
                method="PUT", actor=operator, status=422, code="INVALID_FIELD",
                field="/input/lines/0/allocations/0/qty")
    # Creating and editing an overdrawn draft does not validate stock; queue and confirm do.
    impossible, _ = create_draft(case, f, item, kind="issue", qty="99", index=3, actor=operator)
    case.mutate(impossible + "/confirm", {"expectedVersion": 1}, actor=operator,
                status=409, code="INSUFFICIENT_STOCK", field="/lines/0")
    case.mutate(impossible + "/queue", {"expectedVersion": 1}, actor=operator,
                status=409, code="INSUFFICIENT_STOCK", field="/lines/0")

    owner, login = account(case, "p3b-draft-delete-viewer")
    remove_grants = [grant("read", f.a), grant("catalog_read")]
    set_grants(case, owner, [*remove_grants, grant("receipt", f.a)])
    auth = sign_in(case, owner, login)
    removable, _ = create_draft(case, f, item, index=4, actor=None, headers=auth)
    set_grants(case, owner, remove_grants)
    case.mutate(removable, {"expectedVersion": 1, "input": receipt(item, f.a)}, method="PUT",
                actor=None, headers=auth, status=403, code="FORBIDDEN")
    key = case.request_key()
    remove_input = {"expectedVersion": 1}
    removed = case.mutate(removable, remove_input, method="DELETE", actor=None, headers=auth,
                          request_key=key, status=200)
    case.equal(removed, {"id": removable.rsplit("/", 1)[-1], "removed": True}, "owner with read may remove")
    case.equal(case.mutate(removable, remove_input, method="DELETE", actor=None, headers=auth,
                           request_key=key, status=200, replay=True), removed, "removed draft retained-scope replay")
    case.get(removable, actor=None, headers=auth, status=404, code="NOT_FOUND")
    set_grants(case, owner, [grant("catalog_read")])
    case.mutate(removable, remove_input, method="DELETE", actor=None, headers=auth, request_key=key,
                status=404, code="NOT_FOUND")
    case.equal(case.get(own_path, actor=operator), own | {"eventId": None}, "denied edits left own draft intact")
    case.reconcile()


def draft_edit_opacity(case):
    f = case.fixture()
    item = f.item()
    outsider = f.actor("non-owner", "read", "receipt", "issue")
    identity, login = account(case, "p3b-draft-edit-owner")
    grants = [grant("read", f.a), grant("issue", f.a), grant("receipt", f.a), grant("catalog_read")]
    set_grants(case, identity, grants)
    auth = sign_in(case, identity, login)
    owner = {"actor": None, "headers": auth}
    hidden, _ = create_draft(case, f, item, kind="issue", **owner)
    removed, _ = create_draft(case, f, item, index=1, **owner)
    case.mutate(removed, {"expectedVersion": 1}, method="DELETE", status=200, **owner)
    absent = f"/drafts/{f.id('draft', 2)}"
    invalid = {"expectedVersion": 1, "input": issue(item, f.a, "not a quantity")}
    case.mutate(hidden, invalid, method="PUT", status=422, code="INVALID_FIELD",
                field="/input/lines/0/allocations/0/qty", **owner)
    edit_key = case.request_key()
    edit = {"expectedVersion": 1, "input": issue(item, f.a, "3")}
    for path, actor in ((hidden, {"actor": outsider}), (absent, owner), (hidden, owner)):
        case.mutate(path, edit, method="PUT", request_key="not-a-uuid", status=422,
                    code="INVALID_FIELD", **actor)
    changed = case.mutate(hidden, edit, method="PUT", status=200, request_key=edit_key, **owner)
    case.equal(changed["version"], 2, "visible owner may update a valid issue")
    case.equal(case.mutate(hidden, edit, method="PUT", status=200, request_key=edit_key, replay=True, **owner),
               changed, "visible owner may replay the completed edit")

    targets = ((hidden, edit_key), (absent, case.request_key()), (removed, case.request_key()))
    for actor in ({"actor": outsider}, owner):
        if actor is owner:
            set_grants(case, identity, [grant("catalog_read")])
            session(case, identity, auth)
        for path, key in targets:
            for _ in range(2):
                case.mutate(path, invalid, method="PUT", request_key=key, status=404, code="NOT_FOUND", **actor)
        case.mutate(hidden, edit, method="PUT", request_key=edit_key, status=404, code="NOT_FOUND", **actor)
    case.reconcile()


def deleted_draft_update_replay(case):
    f = case.fixture()
    item = f.item()
    owner = f.actor("owner", "read", "receipt")
    other = f.actor("other", "read", "receipt")
    path, draft = create_draft(case, f, item, actor=owner)
    body = {"expectedVersion": 1, "input": receipt(item, f.a, "3")}
    key = case.request_key()
    updated = case.mutate(path, body, method="PUT", actor=owner, request_key=key, status=200)
    case.equal(updated, draft | {"input": normalize_small_post(body["input"]), "version": 2},
               "draft update returns the normalized new version")
    removed = case.mutate(path, {"expectedVersion": 2}, method="DELETE", actor=owner, status=200)
    case.equal(removed, {"id": draft["id"], "removed": True}, "owner removed the updated draft")
    case.get(path, actor=owner, status=404, code="NOT_FOUND")
    case.equal(case.mutate(path, body, method="PUT", actor=owner, request_key=key, status=200, replay=True),
               updated, "retained scope permits the exact update replay after deletion")
    different = body | {"input": receipt(item, f.a, "4")}
    case.mutate(path, different, method="PUT", actor=owner, request_key=key, status=409, code="KEY_CONFLICT")
    case.mutate(path, body, method="PUT", actor=other, request_key=key, status=404, code="NOT_FOUND")
    case.reconcile()


def draft_races(case):
    for winner in ("edit", "confirm", "delete"):
        f = case.fixture(winner)
        item = f.item()
        prior_receipt(case.seed, f.a, item, 10, time_at(-10))
        path, before = create_draft(case, f, item, kind="issue")
        edit = {"expectedVersion": 1, "input": issue(item, f.a, "3")}
        confirm_input = {"expectedVersion": 1}
        key = case.request_key()
        with Gates(case.controller_dsn, case) as gates:
            held = gates.hold("Before-Commit")
            if winner == "edit":
                first = gates.start("PUT", path, edit, headers=held, request_key=key)
            elif winner == "delete":
                first = gates.start("DELETE", path, confirm_input, headers=held, request_key=key)
            else:
                first = gates.start("POST", path + "/confirm", confirm_input, headers=held, request_key=key)
            blocking = gates.arrived(held)
            if winner == "confirm":
                second = gates.start("PUT", path, edit, request_key=case.request_key())
            else:
                second = gates.start("POST", path + "/confirm", confirm_input, request_key=case.request_key())
            gates.blocked_by(blocking)
            expect_balance(case, item, f.a, "10")
            gates.release(held)
            first_data = case.expect(first.result(), 201 if winner == "confirm" else 200)
            if winner == "delete":
                case.expect(second.result(), 404, code="NOT_FOUND")
            else:
                case.expect(second.result(), 409, code="STALE_VERSION")
        if winner == "delete":
            case.equal(first_data, {"id": before["id"], "removed": True}, "delete wins without posting")
            case.get(path, status=404, code="NOT_FOUND")
            expect_balance(case, item, f.a, "10")
            continue
        if winner == "edit":
            before = before | {"input": normalize_small_post(edit["input"]), "version": 2}
            case.equal(first_data, before, "edit winner advances the review and version")
            key = case.request_key()
            confirm_input = {"expectedVersion": 2}
            first_data = case.mutate(path + "/confirm", confirm_input, request_key=key)
        qty = "3" if winner == "edit" else "2"
        event = case.posted(first_data, kind="issue", effects=effects((f.stock_key(item), "-" + qty)))
        case.equal(case.mutate(path + "/confirm", confirm_input, request_key=key, replay=True),
                   first_data, "exact replay of reviewed draft")
        case.mutate(path, {"expectedVersion": 1}, method="DELETE", status=409, code="STALE_VERSION")
        case.mutate(path, {"expectedVersion": confirm_input["expectedVersion"], "input": issue(item, f.a, "4")},
                    method="PUT", status=409, code="STALE_VERSION")
        got = case.get(path)
        case.equal(got["input"], before["input"], "original reviewed input remains immutable after posting")
        case.equal((got["status"], got["eventId"]), ("posted", event), "draft links to the posted event")
        audit = row(case, "SELECT actor_id,event_id FROM audit WHERE event_id=%s AND action='post'", event)
        case.equal((str(audit["actor_id"]), str(audit["event_id"])), (principal("admin").id, event),
                   "one post audit binds the draft actor and event")
        expect_balance(case, item, f.a, "7" if winner == "edit" else "8")
    case.reconcile()


def prepare_proposal(case, name, actor, auth, *, stock_at=None):
    f = case.fixture(name)
    viewer = f.actor("viewer", "read")
    item = f.item()
    original = str(prior_receipt(case.seed, f.a, item, 8, stock_at or time_at(-3)))
    k = f.stock_key(item)
    grants = [grant("read", f.a), grant("count", f.a), grant("correct", f.a), grant("approve", f.a),
              grant("catalog_read")]
    capability = "dispose" if name.startswith("dispose") else "adjust"
    set_grants(case, actor, [*grants, grant(capability, f.a, "approval")])
    if name.startswith("count"):
        review = count_preview(case, f.id("count", 0), [f.a], [observation(k, "6")], actor=None, headers=auth)
        command, kind, original_id = "count_confirm", "count", None
        body = {"countId": review["id"], "reviewDigest": review["reviewDigest"]}
        direct_path, direct_body = f"/counts/{review['id']}/confirm", {"reviewDigest": review["reviewDigest"]}
        normalized = body
    elif name.startswith("correction"):
        command, kind, original_id = "correction", "correction", original
        direct_path = f"/events/{original}/corrections"
        direct_body = correction("adjust", adjustments=[{"key": k, "delta": "-2"}])
        body = {"originalId": original, "correction": direct_body}
        normalized = body | {"correction": direct_body | {
            "note": None, "replacesCorrectionId": None, "adjustments": [{"key": k, "delta": "-2", "damageFrom": []}],
        }}
    else:
        dispose = capability == "dispose"
        command, kind, original_id = ("dispose" if dispose else "stock_loss"), "issue", None
        direct_path = "/issues"
        direct_body = issue(item, f.a, "2", purpose="dispose" if dispose else "loss")
        body, normalized = direct_body, normalize_small_post(direct_body)
    case.mutate(direct_path, direct_body, actor=None, headers=auth, status=409, code="APPROVAL_REQUIRED")
    inp = {"id": f.id("approval", 0), "command": command, "input": body}
    target = f"/approvals/{inp['id']}"
    req_key = case.request_key()
    result = case.mutate("/approvals", inp, actor=None, headers=auth, request_key=req_key)
    basis = {
        "inputDigest": digest({"command": command, "input": normalized}),
        "effectiveAt": CLOCK, "scope": [{"placeId": f.a, "revision": 0}],
        "rows": [{"key": k, "delta": "-2", "damageFrom": []}],
        "holdingBasis": [{"key": k, "qty": "8", "lotRevision": None}], "loanBasis": [],
    }
    case.equal(result, {"id": inp["id"], "basisDigest": digest(basis), "status": "pending"},
               "independent D-021 approval basis digest")
    meta = row(case, "SELECT * FROM approval WHERE id=%s", inp["id"])
    case.equal((meta["input"], meta["input_digest"], meta["basis"], meta["basis_digest"]),
               (normalized, basis["inputDigest"], basis, digest(basis)), "canonical durable approval evidence")
    verify_receipt(case, actor, req_key, "POST /approvals", 201, result,
                   request_digest("POST /approvals", inp | {"input": normalized}))
    expect_balance(case, item, f.a, "8")
    state = {"id": inp["id"], "command": command, "input": normalized, "basisDigest": digest(basis),
             "status": "pending", "eventId": None}
    case.equal(case.get(target, actor=None, headers=auth), state, "proposer can see pending approval")
    case.equal(case.get(target, actor="approver"), state, "distinct authorized reviewer can see proposal")
    case.get(target, actor=viewer, status=404, code="NOT_FOUND")
    return (f, item, k, target, {"basisDigest": digest(basis)}, grants, capability, kind, original_id,
            direct_path, direct_body, viewer)


def approvals(case):
    actor, login = account(case, "p3b-approval-proposer")
    auth = sign_in(case, actor, login)
    for name in ("dispose", "loss", "count", "correction"):
        (f, item, k, target, reviewed, _, _, kind, original, direct,
         direct_body, viewer) = prepare_proposal(case, name, actor, auth)
        case.mutate(target + "/approve", {"basisDigest": "a" * 64}, actor="approver",
                    status=409, code="REVIEW_REQUIRED", field="/basisDigest")
        case.mutate(target + "/approve", reviewed, actor=None, headers=auth, status=403, code="FORBIDDEN")
        case.mutate(target + "/approve", reviewed, actor=viewer, status=404, code="NOT_FOUND")
        key = case.request_key()
        result = case.mutate(target + "/approve", reviewed, actor="approver", request_key=key,
                             headers={"X-P3A-Clock": time_at(1)})
        event = case.posted(result, kind=kind, original=original, places=(f.a,), effects=effects((k, "-2")),
                            effective=CLOCK, recorded=time_at(1))
        saved = row(case, """SELECT e.actor_id,e.approver_id,a.proposer_id,a.reviewer_id,a.event_id
            FROM approval a JOIN event e ON a.event_id=e.id WHERE a.id=%s""", target.rsplit("/", 1)[-1])
        reviewer = principal("approver").id
        case.equal(tuple(map(str, saved.values())), (actor, reviewer, actor, reviewer, event),
                   "approved effect preserves proposer and distinct reviewer identities")
        verify_receipt(case, reviewer, key, "POST /approvals/{id}/approve", 201, result,
                       request_digest("POST /approvals/{id}/approve", reviewed, {"id": target.rsplit("/", 1)[-1]}))
        case.equal(case.mutate(target + "/approve", reviewed, actor="approver", request_key=key, replay=True),
                   result, "authorized approval replay is structurally equal")
        case.mutate(target + "/approve", reviewed, actor="approver", status=409, code="STALE_VERSION")
        expect_balance(case, item, f.a, "6")

        # Separate direct-grant control for each signed operation.
        other = case.fixture(name + "-direct")
        control_item = other.item()
        other_original = str(prior_receipt(case.seed, other.a, control_item, 8, time_at(-3)))
        control_key = other.stock_key(control_item)
        if name == "count":
            review = count_preview(case, other.id("count", 0), [other.a], [observation(control_key, "6")])
            posted = confirm(case, review)
        elif name == "correction":
            control = correction("adjust", adjustments=[{"key": control_key, "delta": "-2"}])
            posted = case.mutate(f"/events/{other_original}/corrections", control)
        else:
            posted = case.mutate(direct, issue(control_item, other.a, "2", purpose=direct_body["purpose"]))
        event = case.posted(posted, kind=kind, original=other_original if original else None,
                            effects=effects((control_key, "-2")))
        case.equal(row(case, "SELECT approver_id FROM event WHERE id=%s", event)["approver_id"], None,
                   "direct administrator path needs no second approver")

    for name in ("dispose", "loss", "count", "correction"):
        f, item, _, target, basis, *_ = prepare_proposal(case, name + "-stale", actor, auth)
        case.mutate("/receipts", receipt(item, f.a))
        case.mutate(target + "/approve", basis, actor="approver", status=409, code="REVIEW_REQUIRED")
        expect_balance(case, item, f.a, "9")
        f, item, _, target, basis, grants, *_ = prepare_proposal(case, name + "-revoked", actor, auth)
        set_grants(case, actor, grants)
        case.mutate(target + "/approve", basis, actor="approver", status=403, code="FORBIDDEN")
        expect_balance(case, item, f.a, "8")
    f = case.fixture("matching")
    item = f.item()
    prior_receipt(case.seed, f.a, item, 5, time_at(-3))
    set_grants(case, actor, [grant("read", f.a), grant("count", f.a), grant("catalog_read")])
    review = count_preview(case, f.id("count", 0), [f.a], [observation(f.stock_key(item), "5")],
                           actor=None, headers=auth)
    value = confirm(case, review, actor=None, headers=auth)
    case.posted(value, kind="count", effects=(), places=(f.a,))
    case.mutate("/receipts", receipt(item, f.a, when=time_at(-2)), status=409, code="COUNT_BOUNDARY")
    case.reconcile()


def count_session_ownership(case):
    f = case.fixture()
    item = f.item()
    prior_receipt(case.seed, f.a, item, 8, time_at(-3))
    owner, login = account(case, "p3b-count-owner")
    set_grants(case, owner, [grant("read", f.a), grant("count", f.a), grant("adjust", f.a),
                             grant("catalog_read")])
    auth = sign_in(case, owner, login)
    k = f.stock_key(item)
    review = count_preview(case, f.id("count", 0), [f.a], [observation(k, "6")], actor=None, headers=auth)
    path = f"/counts/{review['id']}"
    case.get(path, actor=None, headers=auth)
    expect_balance(case, item, f.a, "8", actor="admin")

    key = case.request_key()
    denied = {"actor": "admin", "status": 404, "code": "NOT_FOUND"}
    hidden = case.get(path, **denied)
    for _ in range(2):
        case.equal(confirm(case, review, request_key=key, **denied), hidden,
                   "administrator receives the same count denial on read, confirm and retry")

    posted = confirm(case, review, actor=None, headers=auth, request_key=key)
    case.posted(posted, kind="count", effects=effects((k, "-2")), places=(f.a,))
    saved = case.db.receipt(owner, key, "POST /counts/{id}/confirm")
    case.check(saved is not None, "owner confirmation has a durable receipt")
    case.equal(saved["targets"]["resources"], [{"type": "count", "id": review["id"], "ownerId": owner}],
               "confirmation receipt retains count ownership")
    case.equal(confirm(case, review, actor=None, headers=auth, request_key=key, replay=True), posted,
               "owner can replay the successful confirmation")
    case.equal(case.get(path, **denied), hidden, "posting does not expose the count to an administrator")
    case.equal(confirm(case, review, request_key=key, **denied), hidden,
               "the owner's committed receipt does not expose a replay to an administrator")
    expect_balance(case, item, f.a, "6")
    case.reconcile()


def count_confirmation_stage_five(case):
    f = case.fixture()
    item = f.item()
    prior_receipt(case.seed, f.a, item, 8, time_at(-3))
    owner = f.actor("owner", "read", "count", "adjust")
    k = f.stock_key(item)
    first = count_preview(case, f.id("count", 0), [f.a], [observation(k, "6")], actor=owner)
    key = case.request_key()
    confirm(case, first | {"reviewDigest": "0" * 64}, actor=owner, request_key=key,
            status=409, code="REVIEW_REQUIRED", field="/reviewDigest")
    case.posted(confirm(case, first, actor=owner, request_key=key), kind="count",
                places=(f.a,), effects=effects((k, "-2")))
    confirm(case, first, actor=owner, status=409, code="STALE_VERSION")

    clock = time_at(1)
    newer = count_preview(case, f.id("count", 1), [f.a], [observation(k, "6")], actor=owner, clock=clock)
    case.posted(confirm(case, newer, actor=owner, headers={"X-P3A-Clock": clock}),
                kind="count", places=(f.a,), effects=(), recorded=clock)
    confirm(case, first, actor=owner, headers={"X-P3A-Clock": clock}, status=409, code="STALE_VERSION")

    pending = count_preview(case, f.id("count", 2), [f.a], [observation(k, "6")], actor=owner, clock=clock)
    case.mutate("/receipts", receipt(item, f.a), headers={"X-P3A-Clock": time_at(2)})
    case.check(row(case, """SELECT c.event_id IS NULL AND p.revision > s.place_revision AS stale_pending
        FROM count_session c JOIN count_scope s ON s.count_id=c.id JOIN place p ON p.id=s.place_id
        WHERE c.id=%s AND p.id=%s""", pending["id"], f.a)["stale_pending"],
        "pending count retains the older scope revision")
    confirm(case, pending, actor=owner, headers={"X-P3A-Clock": time_at(2)}, status=409, code="REVIEW_REQUIRED")
    expect_balance(case, item, f.a, "7", headers={"X-P3A-Clock": time_at(2)})
    case.reconcile()


def approval_unavailable_basis(case):
    f = case.fixture("conversion")
    item = f.item(factor="2")
    prior_receipt(case.seed, f.a, item, 8, time_at(-3))
    proposer, login = account(case, "p3b-approval-conversion")
    set_grants(case, proposer, [grant("read", f.a), grant("dispose", f.a, "approval"), grant("catalog_read")])
    auth = sign_in(case, proposer, login)
    disposal = issue(item, f.a, purpose="dispose", base="pk", allocation_qty="2")
    proposal = case.mutate("/approvals", {
        "id": f.id("approval", 0), "command": "dispose", "input": disposal,
    }, actor=None, headers=auth)
    approve = f"/approvals/{proposal['id']}/approve"
    body = {"basisDigest": proposal["basisDigest"]}
    key = case.request_key()
    original = case.get(f"/items/{item}")
    form = {name: value for name, value in original.items() if name not in ("id", "version")}
    bad_conversion = form | {"expectedVersion": original["version"],
                             "conversions": [{"entryUnit": "pk", "factor": "1.5"}]}
    revised = case.mutate(f"/items/{item}", bad_conversion, method="PUT", status=200)
    case.mutate("/issues", disposal, status=422, code="UNREPRESENTABLE_QTY", field="/lines/0/qty")
    case.mutate(approve, body, request_key=key, actor="approver", status=409, code="REVIEW_REQUIRED")
    expect_balance(case, item, f.a, "8")
    case.mutate(f"/items/{item}", form | {"expectedVersion": revised["version"]}, method="PUT", status=200)
    posted = case.mutate(approve, body, request_key=key, actor="approver")
    case.posted(posted, kind="issue", effects=effects((f.stock_key(item), "-2")))
    expect_balance(case, item, f.a, "6")

    f, item, k, target, reviewed, grants, capability, _, _, direct, direct_body, _ = prepare_proposal(
        case, "count-other-route", proposer, auth)
    set_grants(case, proposer, [*grants, grant(capability, f.a)])
    posted = case.mutate(direct, direct_body, actor=None, headers=auth)
    case.posted(posted, kind="count", effects=effects((k, "-2")), places=(f.a,))
    case.mutate(target + "/approve", reviewed, actor="approver", status=409, code="STALE_VERSION")
    approval = case.get(target, actor="approver")
    case.equal((approval["status"], approval["eventId"]), ("pending", None),
               "stale approval does not claim the direct count's event or post again")
    expect_balance(case, item, f.a, "6")
    case.reconcile()


def approval_clock_before_pin(case):
    proposer, login = account(case, "p3b-approval-clock")
    auth = sign_in(case, proposer, login)
    f, item, k, target, reviewed, *_ = prepare_proposal(case, "dispose-clock", proposer, auth,
                                                        stock_at=time_at(-10))
    key = case.request_key()
    case.mutate(target + "/approve", reviewed, actor="approver", request_key=key,
                headers={"X-P3A-Clock": time_at(-6)}, status=422, code="INVALID_TIME")
    clock = time_at(1)
    posted = case.mutate(target + "/approve", reviewed, actor="approver", request_key=key,
                         headers={"X-P3A-Clock": clock})
    case.posted(posted, kind="issue", places=(f.a,), effects=effects((k, "-2")), effective=CLOCK, recorded=clock)
    expect_balance(case, item, f.a, "6")
    case.reconcile()


def approval_error_order(case):
    f = case.fixture(live=False)
    item = f.item()
    proposer = f.actor("loss-proposer", "read")
    set_grants(case, principal(proposer).id,
               [grant("read", f.a), grant("adjust", f.a, "approval"), grant("catalog_read")])
    key = case.request_key()
    loss = issue(item, f.a, "2", purpose="loss", when=time_at(6))
    proposal = {"id": f.id("approval", 0), "command": "stock_loss", "input": loss}
    case.mutate("/approvals", proposal, actor=proposer, request_key=key, status=409, code="ROOM_PHASE")
    opening = {"roomId": f.a, "expectedRevision": 0, "targets": [{"key": f.stock_key(item), "qty": "8"}]}
    revised = case.mutate("/openings/replace", opening)
    case.mutate(f"/rooms/{f.a}/go-live", {"expectedRevision": revised["revision"]}, status=200)
    case.mutate("/approvals", proposal, actor=proposer, request_key=key, status=422, code="INVALID_TIME")
    valid = case.mutate("/approvals", proposal | {"input": loss | {"effectiveAt": None}},
                        actor=proposer, request_key=key)
    case.equal(valid["status"], "pending", "proposal succeeds once both phase and time are valid")

    original = str(prior_receipt(case.seed, f.b, item, 5, time_at(-3)))
    outsider = f.actor("provenance-outsider", "read", "correct")
    path = f"/events/{original}"
    case.get(path, actor=outsider, status=404, code="NOT_FOUND")
    provenance = correction("provenance")
    body = {"id": f.id("approval", 1), "command": "correction",
            "input": {"originalId": original, "correction": provenance}}
    for actor in (outsider, "admin"):
        case.mutate("/approvals", body, actor=actor, status=422, code="INVALID_FIELD",
                    field="/input/correction/mode")
    posted = case.mutate(path + "/corrections", provenance)
    case.posted(posted, kind="provenance", original=original, places=(f.b,), effects=())
    case.reconcile()


def expect_failed_draft_job(case, job, error, *, actor=None, headers=None):
    before = case.db.state_hash(exclude=("outbox", "outbox_effect"))
    case.adapter.worker(job, clock=CLOCK)
    case.equal(case.get(f"/jobs/{job}", actor=actor, headers=headers),
               {"id": job, "status": "failed", "eventId": None, "errorCode": error},
               "job is terminal with the underlying command error")
    case.equal(case.db.state_hash(exclude=("outbox", "outbox_effect")), before,
               "failed job leaves stock, receipts and associations intact")
    worker_invariants(case)
    after = case.db.state_hash()
    case.adapter.worker(job, clock=CLOCK)
    case.equal(case.db.state_hash(), after, "failed job has no effects on redelivery")


def account_disable_enable(case):
    f = case.fixture()
    item = f.item()
    identity, login = account(case, "p3b-operator-disable")
    set_grants(case, identity, [grant("read", f.a), grant("receipt", f.a), grant("catalog_read")])
    auth = sign_in(case, identity, login)
    other_session = sign_in(case, identity, login)
    owner = {"actor": None, "headers": auth}
    path, _ = create_draft(case, f, item, **owner)
    request = {"expectedVersion": 1}
    queue = case.mutate(path + "/queue", request, status=202, **owner)
    job = queue["jobId"]
    saved = row(case, "SELECT enabled,auth_rev FROM account WHERE id=%s", identity)
    case.equal(rows(case, "SELECT count(*) AS count FROM auth_session WHERE account_id=%s", identity),
               [{"count": 2}], "disable fixture holds two independent sessions")
    disable_reason = "Synthetic P3b disable control"
    enable_reason = "Synthetic P3b enable control"
    case.adapter.run("account-disable", "--account", identity, "--reason", disable_reason)
    case.equal(row(case, "SELECT enabled,auth_rev FROM account WHERE id=%s", identity),
               {"enabled": False, "auth_rev": saved["auth_rev"] + 1}, "disable advances auth revision")
    session(case, identity, auth, valid=False)
    session(case, identity, other_session, valid=False)
    case.expect(request_login(case, login, FIXTURE_PASSWORD).json(), 401, code="UNAUTHENTICATED")

    case.adapter.run("account-enable", "--account", identity, "--reason", enable_reason)
    case.equal(row(case, "SELECT enabled,auth_rev FROM account WHERE id=%s", identity),
               {"enabled": True, "auth_rev": saved["auth_rev"] + 2}, "enable advances auth revision")
    case.equal(rows(case, "SELECT 1 FROM auth_session WHERE account_id=%s", identity), [],
               "neither pre-disable session survives re-enable")
    session(case, identity, auth, valid=False)
    session(case, identity, other_session, valid=False)
    audit = rows(case, "SELECT evidence FROM audit WHERE object_key=%s ORDER BY id", identity)
    reasons = [reason for entry in audit for reason in (disable_reason, enable_reason)
               if reason in str(entry["evidence"])]
    case.equal(reasons, [disable_reason, enable_reason], "one audit entry per operator command and reason")

    new = sign_in(case, identity, login)
    session(case, identity, new)
    expect_failed_draft_job(case, job, "UNAUTHENTICATED", headers=new)
    expect_balance(case, item, f.a, "0")
    posted = case.mutate(path + "/confirm", request, actor=None, headers=new)
    case.posted(posted, kind="receipt", effects=effects((f.stock_key(item), "2")))
    case.reconcile()


def post_with_reclaimed_lease(case, job, queued_payload):
    business_before = case.db.state_hash(exclude=("outbox", "outbox_effect"))
    with Gates(case.controller_dsn, case) as gates:
        first_gate = gates.hold("Draft-Worker-First-Lease")
        first = gates.parallel(case.adapter.worker, job, clock=CLOCK, before=Gates.number(first_gate))
        pid = gates.arrived(first_gate)
        first_lease = row(case, "SELECT state,tries,lease_token,payload FROM outbox WHERE id=%s", job)
        case.check(first_lease["state"] == "leased" and first_lease["lease_token"] is not None,
                   "queued draft has a durable first lease")
        case.equal(first_lease["tries"], 1, "first lease counts as one attempt before publication")
        case.equal(first_lease["payload"], queued_payload, "first claim preserves the enqueued payload")
        gates.terminate_waiter(first_gate, pid, require_xid=False)
        gates.release(first_gate)
        try:
            first.result()
        except RuntimeError:
            # Some wrappers surface the deliberately terminated gate as a command failure.
            pass
        case.equal(case.db.state_hash(exclude=("outbox", "outbox_effect")), business_before,
                   "interrupted draft delivery committed neither stock nor receipts")
        worker_invariants(case)

        second_gate = gates.hold("Draft-Worker-Reclaimed-Lease")
        second = gates.parallel(case.adapter.worker, job, clock=time_at(1, microseconds=1),
                                before=Gates.number(second_gate))
        gates.arrived(second_gate)
        second_lease = row(case, "SELECT state,tries,lease_token,payload FROM outbox WHERE id=%s", job)
        case.check(second_lease["state"] == "leased" and second_lease["lease_token"] is not None
                   and second_lease["lease_token"] != first_lease["lease_token"], "redelivery owns a new lease")
        case.equal(second_lease["tries"], 2, "expired first lease used the same retry budget")
        case.equal(second_lease["payload"], queued_payload, "redelivery preserves the enqueued payload")
        gates.release(second_gate)
        second.result()
    case.result.retries += 1


def posting_receipt_key(case, event_id):
    # Find the receipt by the observed event. The command namespace and the
    # relationship to the opaque outbox key are private to the engine.
    try:
        receipts = rows(case, """SELECT request_key::text AS key FROM request_receipt
            WHERE response #>> '{data,eventId}'=%s""", event_id)
        case.equal(len(receipts), 1, "queued event has exactly one internal posting receipt")
    except Exception:
        case.result.reconciliation_failures += 1
        raise
    return receipts[0]["key"]


def queued_drafts(case):
    for fault in ("none", "revoked", "stale", "deleted", "logout"):
        f = case.fixture(fault)
        item = f.item()
        actor_name = "p3b-queued-" + fault
        identity, login = account(case, actor_name)
        grants = [grant("read", f.a), grant("catalog_read")]
        set_grants(case, identity, [*grants, grant("receipt", f.a)])
        auth = sign_in(case, identity, login)
        path, draft = create_draft(case, f, item, actor=None, headers=auth)
        key = case.request_key()
        body = {"expectedVersion": 1}
        queued = case.mutate(path + "/queue", body, actor=None, headers=auth, request_key=key, status=202)
        job = queued["jobId"]
        case.equal(queued, {"jobId": job, "status": "queued"}, "queued reply")
        case.equal(case.mutate(path + "/queue", body, actor=None, headers=auth, request_key=key,
                               status=202, replay=True), queued, "exact queue replay yields the original intent")
        saved = row(case, "SELECT * FROM outbox WHERE id=%s", job)
        session_digest = sha256(token_bytes(auth["Cookie"].split("=", 1)[1]))
        case.equal((saved["topic"], saved["effect_key"], str(saved["actor_id"]), saved["state"]),
                   ("draft_post", draft["id"] + ":1", identity, "ready"), "durable queued draft identity")
        queued_payload = saved["payload"]
        case.check("requestKey" in queued_payload, "intent captures its posting key at enqueue")
        case.equal(queued_payload, {"draftId": draft["id"], "expectedVersion": 1,
                                    "requestKey": queued_payload["requestKey"], "sessionDigest": session_digest},
                   "captured draft, version and initiating session digest")
        case.get("/jobs/" + job, status=404, code="NOT_FOUND")
        case.equal(case.get("/jobs/" + job, actor=None, headers=auth),
                   {"id": job, "status": "ready", "eventId": None, "errorCode": None}, "owner can read own queued intent")
        if fault == "revoked":
            set_grants(case, identity, grants)
            case.mutate(path + "/confirm", body, actor=None, headers=auth, status=403, code="FORBIDDEN")
        if fault == "stale":
            case.mutate(path, body | {"input": receipt(item, f.a, "3")}, actor=None, headers=auth,
                        method="PUT", status=200)
        if fault == "deleted":
            removed = case.mutate(path, body, actor=None, headers=auth, method="DELETE", status=200)
            case.equal(removed, {"id": draft["id"], "removed": True}, "queued draft may be deleted")
            case.get(path, actor=None, headers=auth, status=404, code="NOT_FOUND")
            expect_failed_draft_job(case, job, "STALE_VERSION", headers=auth)
            case.get(f"/jobs/{job}", status=404, code="NOT_FOUND")
            set_grants(case, identity, [grant("catalog_read")])
            case.get(f"/jobs/{job}", actor=None, headers=auth, status=404, code="NOT_FOUND")
            set_grants(case, identity, grants)
            case.equal(case.get(f"/jobs/{job}", actor=None, headers=auth),
                       {"id": job, "status": "failed", "eventId": None, "errorCode": "STALE_VERSION"},
                       "restoring retained read scope restores the failed job's visibility")
            expect_balance(case, item, f.a, "0")
            continue
        if fault == "logout":
            case.expect(case.client.send("DELETE", "/session", actor=None, headers=auth), 200)
        if fault == "none":
            client_item = f.item(1)
            client_body = receipt(client_item, f.a)
            client_post = case.mutate("/receipts", client_body, actor=None, headers=auth, request_key=key)
            case.posted(client_post, kind="receipt", effects=effects((f.stock_key(client_item), "1")))
            post_with_reclaimed_lease(case, job, queued_payload)
        else:
            before = case.db.state_hash(exclude=("outbox", "outbox_effect"))
            case.adapter.worker(job, clock=CLOCK)
        final = row(case, "SELECT state,error_code,payload FROM outbox WHERE id=%s", job)
        case.equal(final.pop("payload"), queued_payload, "terminal delivery preserves the enqueued payload")
        if fault != "none":
            case.equal(final, {"state": "failed", "error_code": {
                "revoked": "FORBIDDEN", "stale": "STALE_VERSION", "logout": "UNAUTHENTICATED",
            }[fault]}, "terminal worker denial reports underlying command failure")
            case.equal(case.db.state_hash(exclude=("outbox", "outbox_effect")), before,
                       "denied queued draft leaves all business state unchanged")
            expect_balance(case, item, f.a, "0")
        else:
            case.equal(final, {"state": "done", "error_code": None}, "authorized queued draft completes")
            got = case.get(path, actor=None, headers=auth)
            case.equal((got["status"], got["input"]), ("posted", draft["input"]), "worker posted the reviewed draft")
            event = got["eventId"]
            case.effects(event, effects((f.stock_key(item), "2")))
            case.equal(case.db.event_counts(event)["audit"], 1, "one atomic worker post audit")
            stored_key = posting_receipt_key(case, event)
            case.equal(case.mutate("/receipts", client_body, actor=None, headers=auth, request_key=key, replay=True),
                       client_post, "worker preserves the pre-existing client receipt at the queue key")
            if stored_key != key:
                second_post = case.mutate("/receipts", client_body, actor=None, headers=auth, request_key=stored_key)
                case.posted(second_post, kind="receipt", effects=effects((f.stock_key(client_item), "1")))
                case.equal(case.mutate("/receipts", client_body, actor=None, headers=auth, request_key=stored_key,
                                       replay=True), second_post, "client receipt at the stored UUID replays its own event")
            case.equal(rows(case, """SELECT DISTINCT s.event_id::text AS id FROM stock_delta s
                JOIN holding h ON h.id=s.holding_id WHERE h.item_id=%s""", item), [{"id": event}],
                       "queued intent committed exactly one posting")
            expect_balance(case, item, f.a, "2", asOf=time_at(1, microseconds=1))
            expect_balance(case, client_item, f.a, "1" if stored_key == key else "2")
            case.equal(posting_receipt_key(case, event), stored_key, "client writes preserve the sole internal receipt")
            case.equal(case.get("/jobs/" + job, actor=None, headers=auth),
                       {"id": job, "status": "done", "eventId": event, "errorCode": None}, "job exposes own event")
            state = case.db.state_hash()
            case.adapter.worker(job, clock=CLOCK)
            case.equal(case.db.state_hash(), state, "worker redelivery makes no second effect or post")
        worker_invariants(case)
    case.reconcile()
