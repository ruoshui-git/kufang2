"""HTTP requests and expected signed effects, built from fixture intent."""

from datetime import timedelta

from .oracle import Key, minor
from .wire import CLOCK, count_basis, digest, instant, instant_text, normalize_count


def time_at(minutes=0, *, microseconds=0):
    return instant_text(instant(CLOCK) + timedelta(minutes=minutes, microseconds=microseconds))


def at(lines, when=None, **fields):
    return {"effectiveAt": when, "lines": lines, **fields}


def line(item, qty, *, lot=None, unit=None, base="ea", allocation_qty=None, uses=None, **fields):
    allocation = {"lotId": lot, "unitId": unit, "qty": allocation_qty or qty}
    if uses is not None:
        allocation["damageFrom"] = uses
    return {"itemId": item, "entryUnit": base, "qty": qty, "allocations": [allocation], **fields}


def receipt(item, where, qty="1", *, when=None, **trace):
    return at([line(item, qty, to=where, **trace)], when)


def from_line(item, source, qty, *, condition="fit", **fields):
    return line(item, qty, condition=condition, **{"from": source}, **fields)


def move(item, source, target, qty="1", *, when=None, **trace):
    return at([from_line(item, source, qty, to=target, **trace)], when)


def condition_move(item, source, target, qty="1", *, when=None, **trace):
    return at([line(item, qty, to=target, **{"from": source}, **trace)], when)


def issue(item, source, qty="1", *, when=None, purpose="distribution", **trace):
    return at([from_line(item, source, qty, **trace)], when, purpose=purpose)


def checkout(item, place, member, allocation, qty="1", *, when=None, due=None, **trace):
    return at([line(item, qty, loanAllocationIds=[allocation], **{"from": place}, **trace)],
              when, memberId=member, dueOn=due)


def settle(allocation, member, place=None, qty="1", *, outcome="returned", when=None, lot=None, unit=None):
    return at([{"loanAllocationId": allocation, "memberId": member, "qty": qty, "lotId": lot,
                "unitId": unit, "outcome": outcome, "to": place}], when)


def correction(mode, when=None, **fields):
    return {"effectiveAt": when, "mode": mode, "reason": "Synthetic correction", **fields}


def observation(key, qty, **fields):
    return {"key": key, "qty": qty, **fields}


def count_preview(case, id_, places, rows, *, when=None, clock=CLOCK, actor="admin", headers=None):
    body = {"id": id_, "placeIds": places, "observedAt": when, "observations": rows}
    normalized = normalize_count(body)
    when = instant(when) if when is not None else instant(clock)
    clock_dt = instant(clock)
    applied = min(when, clock_dt)
    with case.db.snapshot():
        revisions = {str(row["id"]): row["revision"] for row in case.db.rows(
            "SELECT id,revision FROM place WHERE id=ANY(%s::uuid[])", (places,)
        )}
        baselines = case.db.rows("""
            SELECT DISTINCT h.place_id, h.item_id, h.condition, h.lot_id, h.tracked_unit_id
             FROM stock_delta d JOIN holding h ON h.id=d.holding_id
             WHERE h.place_id=ANY(%s::uuid[]) AND d.effective_at<=%s
        """, (places, applied))
    from .db import key
    from .oracle import fold, quantity
    events, loans, _ = case.db.core()
    effective = fold(events, loans, as_of=applied)
    known = {key(row) for row in baselines}
    observed = {Key.wire(row["key"]): row for row in normalized["observations"]}

    def review_row(k):
        row = observed.get(k, {})
        return {"key": {"placeId": k.place, "itemId": k.item, "condition": k.condition,
                        "lotId": k.lot, "unitId": k.unit}, "baseline": quantity(effective.stock[k]),
                "observed": row.get("qty"), "reason": row.get("reason"), "damageFrom": row.get("damageFrom", [])}

    basis = count_basis(id_, instant_text(applied), when < clock_dt, revisions,
                        [review_row(k) for k in known | observed.keys()])
    result = case.mutate("/counts", body, actor=actor, headers=(headers or {}) | {"X-P3A-Clock": clock})
    expected = {name: basis[name] for name in ("id", "observedAt", "rows")} | {"reviewDigest": digest(basis)}
    case.equal(result, expected, "independent count review, scope revision digest and baseline")
    return result


def confirm(case, review, **options):
    return case.mutate(f"/counts/{review['id']}/confirm", {"reviewDigest": review["reviewDigest"]}, **options)


def expect_balance(case, item, place, fit, *, damaged="0", outstanding="0", base="ea", actor="admin", **query):
    from .oracle import quantity
    on_hand = minor(fit) + minor(damaged)
    actual = case.get("/balances", itemId=item, placeId=place, actor=actor, **query)
    case.equal(actual, {"itemId": item, "baseUnit": base, "fit": fit, "damaged": damaged,
                       "onHand": quantity(on_hand), "outstanding": outstanding,
                       "accounted": quantity(on_hand + minor(outstanding))}, "scoped balance")
    return actual


def effects(*pairs):
    return tuple((Key.wire(k), minor(qty)) for k, qty in pairs)
