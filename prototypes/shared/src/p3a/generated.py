"""Repeatable command histories with outcomes derived from a pure model."""

import random
from collections import Counter
from dataclasses import dataclass

from .commands import (checkout, condition_move, confirm, correction, count_preview, effects, expect_balance,
                       issue, move, observation, receipt, settle, time_at)
from .oracle import Event, Key, Stock, StockModel, fold, minor
from .wire import CLOCK, instant

SEEDS = (101, 206, 313, 1017)
WORKFLOW_COHORTS = 2


def smoke(case):
    f = case.fixture()
    item = f.item()
    a = f.stock_key(item)
    case.mutate("/receipts", receipt(item, f.a, "7"))
    key = case.request_key()
    transfer = move(item, f.a, f.b, "3")
    result = case.mutate("/transfers", transfer, request_key=key)
    case.mutate("/issues", issue(item, f.b, "4"), status=409, code="INSUFFICIENT_STOCK", field="/lines/0")
    case.equal(case.mutate("/transfers", transfer, request_key=key, replay=True), result, "fixed trace transfer replay")
    read = count_preview(case, f.id("count", 0), [f.a], [observation(a, "3")])
    case.posted(confirm(case, read), kind="count", effects=effects((a, "-1")))
    expect_balance(case, item, f.a, "3")
    expect_balance(case, item, f.b, "3")
    case.equal(len(case.db.item_rows(f.b, item)), 1, "one position after fixed trace")
    case.reconcile()


def trace(seed, cohort, subjects, depth=8):
    rng = random.Random(seed * 1000 + cohort)
    for serial in range(1, depth + 1):
        kind = rng.choice(("receipt", "issue", "transfer"))
        index = rng.randrange(2)
        source, target = subjects[index], subjects[1 - index]
        amount = rng.randint(1, 9)
        # Ties and explicit out-of-record-order events are generated deterministically.
        when = time_at(-rng.choice((0, 0, 5, 10)))
        raw = {"receipt": ((source, amount),), "issue": ((source, -amount),),
               "transfer": ((source, -amount), (target, amount))}[kind]
        event = Event(serial, instant(when), tuple(Stock(k, minor(qty)) for k, qty in raw), kind=kind)
        yield event, source, target, str(amount), when


def run(case):
    f = case.fixture()
    for seed in SEEDS:
        for cohort in range(32):
            item = f.item(seed * 100 + cohort)
            keys = (Key(f.a, item), Key(f.b, item))
            model = StockModel()
            for event, source, target, qty, when in trace(seed, cohort, keys):
                model, expected = model.post(event)
                if event.kind == "receipt":
                    body, route = receipt(item, source.place, qty, when=when), "/receipts"
                elif event.kind == "issue":
                    body, route = issue(item, source.place, qty, when=when), "/issues"
                else:
                    body, route = move(item, source.place, target.place, qty, when=when), "/transfers"
                try:
                    if expected is None:
                        response = case.mutate(route, body)
                        case.posted(response, kind=event.kind,
                                    effects=tuple((leg.key, leg.qty) for leg in event.stock), effective=when)
                    else:
                        case.mutate(route, body, status=409, code=expected,
                                    field="/lines/0" if expected == "INSUFFICIENT_STOCK" else None)
                    projection = fold(model.events)
                    for key in keys:
                        actual = sum(minor(row["qty"]) for row in case.db.item_rows(key.place, item))
                        case.equal(actual, projection.stock[key], "state matches reference transition")
                except (AssertionError, ValueError) as error:
                    raise AssertionError(f"seed={seed}, history={cohort}, step={event.id}: {error}") from error
            for when in (time_at(-10), time_at(-5), CLOCK):
                projection = fold(model.events, as_of=instant(when))
                rows = case.get("/holdings", itemId=item, asOf=when)["rows"]
                expected = Counter({k.place: projection.stock[k] for k in keys if projection.stock[k]})
                case.equal(Counter({row["placeId"]: minor(row["qty"]) for row in rows}), expected,
                           "effective snapshots match model at each generated cutoff")
    case.reconcile()


@dataclass(frozen=True)
class Workflow:
    lent: int
    partial: int
    damage: int
    repaired: int
    count_difference: int
    damaged_return: bool


def workflow(seed, cohort):
    randomizer = random.Random(f"custody/{seed}/{cohort}")
    lent = randomizer.randint(2, 6)
    damage = randomizer.randint(1, 4)
    return Workflow(lent, randomizer.randrange(1, lent), damage, randomizer.randint(1, damage),
                    randomizer.choice((-1, 0, 1)), randomizer.choice((False, True)))


def loan_effect(case, event, loan, qty, outcome):
    with case.db.snapshot():
        rows = case.db.rows("SELECT loan_allocation_id,qty,outcome FROM loan_delta WHERE event_id=%s", (event,))
    case.equal([(str(row["loan_allocation_id"]), minor(row["qty"]), row["outcome"]) for row in rows],
               [(loan, minor(qty), outcome)], "exact generated loan effect")


def fungible_workflow(case, f, plan):
    item = f.item()
    loan, member = f.id("loan", 0), f.members[0]
    fit = f.stock_key(item)
    damaged = fit | {"condition": "damaged"}
    returned_condition = "damaged" if plan.damaged_return else "fit"
    returned = f.stock_key(item, place=f.b, condition=returned_condition)
    outcome = "damaged" if plan.damaged_return else "returned"
    initial = plan.lent + plan.damage + 1
    case.posted(case.mutate("/receipts", receipt(item, f.a, str(initial), when=time_at(-20))),
                kind="receipt", effective=time_at(-20), effects=effects((fit, initial)))
    checkout_event = case.posted(case.mutate("/loans", checkout(item, f.a, member, loan, str(plan.lent),
                                                             when=time_at(-19))),
                                kind="checkout", effective=time_at(-19), effects=effects((fit, -plan.lent)))
    loan_effect(case, checkout_event, loan, plan.lent, "checkout")
    expect_balance(case, item, f.a, str(initial - plan.lent), outstanding=str(plan.lent))
    settled = case.posted(case.mutate("/settlements", settle(loan, member, f.b, str(plan.partial), outcome=outcome,
                                                           when=time_at(-18))),
                          kind="settle", effective=time_at(-18), effects=effects((returned, plan.partial)))
    loan_effect(case, settled, loan, -plan.partial, outcome)
    expect_balance(case, item, f.a, str(initial - plan.lent), outstanding=str(plan.lent - plan.partial))
    case.mutate("/settlements", settle(loan, member, f.b, str(plan.lent)), status=409,
                code="LOAN_REMAINDER", field="/lines/0")
    returned_fit = "0" if plan.damaged_return else str(plan.partial)
    returned_damaged = str(plan.partial) if plan.damaged_return else "0"
    expect_balance(case, item, f.b, returned_fit, damaged=returned_damaged)
    reverse = case.posted(case.mutate(f"/events/{settled}/corrections", correction("reverse", time_at(-17))),
                          kind="reverse", original=settled, effective=time_at(-17),
                          effects=effects((returned, -plan.partial)))
    loan_effect(case, reverse, loan, plan.partial, "reverse")
    expect_balance(case, item, f.a, str(initial - plan.lent), outstanding=str(plan.lent))
    expect_balance(case, item, f.b, "0")
    expect_balance(case, item, f.b, returned_fit, damaged=returned_damaged, asOf=time_at(-18))

    arrival = case.posted(case.mutate("/damage", condition_move(item, f.a, f.a, str(plan.damage),
                                                              when=time_at(-16))),
                          kind="damage", effective=time_at(-16),
                          effects=effects((fit, -plan.damage), (damaged, plan.damage)))
    credit, = [row for row in case.db.effect(arrival) if row["qty"] > 0]
    sources = [{"deltaId": str(credit["id"]), "qty": str(plan.repaired)}]
    repair = case.mutate("/repairs", condition_move(item, f.a, f.a, str(plan.repaired), uses=sources,
                                                    when=time_at(-15)))
    case.posted(repair, kind="repair", effective=time_at(-15),
                effects=effects((damaged, -plan.repaired), (fit, plan.repaired)))
    expected_fit = initial - plan.lent - plan.damage + plan.repaired
    expected_damaged = plan.damage - plan.repaired
    expect_balance(case, item, f.a, str(expected_fit), damaged=str(expected_damaged), outstanding=str(plan.lent))
    observed = expected_fit + plan.count_difference
    review = count_preview(case, f.id("count", 0), [f.a], [observation(fit, str(observed))])
    delta = effects((fit, plan.count_difference)) if plan.count_difference else ()
    case.posted(confirm(case, review), kind="count", effects=delta, places=(f.a,))
    expect_balance(case, item, f.a, str(observed), damaged=str(expected_damaged), outstanding=str(plan.lent))
    expect_balance(case, item, f.a, str(expected_fit), damaged=str(expected_damaged),
                   outstanding=str(plan.lent), asOf=time_at(-15))


def serial_workflow(case, f, plan):
    item = f.item(1, tracking="serial")
    unit, loan, member = f.unit(item, 0), f.id("loan", 1), f.members[0]
    origin = f.stock_key(item, unit=unit)
    destination = f.stock_key(item, place=f.b, unit=unit)
    returned = destination | {"condition": "damaged" if plan.damaged_return else "fit"}
    outcome = "damaged" if plan.damaged_return else "returned"
    case.mutate("/receipts", receipt(item, f.a, unit=unit))
    checked = case.posted(case.mutate("/loans", checkout(item, f.a, member, loan, unit=unit)),
                          kind="checkout", effects=effects((origin, "-1")))
    loan_effect(case, checked, loan, 1, "checkout")
    count_id = f.id("count", 1)
    case.mutate("/counts", {"id": count_id, "placeIds": [f.b], "observations": [observation(returned, "1")]},
                status=409, code="DEPENDENCY", field="/observations/0")
    settled = case.posted(case.mutate("/settlements", settle(loan, member, f.b, outcome=outcome, unit=unit)),
                          kind="settle", effects=effects((returned, "1")))
    loan_effect(case, settled, loan, -1, outcome)
    reversed_event = case.posted(case.mutate(f"/events/{settled}/corrections", correction("reverse")),
                                 kind="reverse", original=settled, effects=effects((returned, "-1")))
    loan_effect(case, reversed_event, loan, 1, "reverse")
    case.equal(case.get("/holdings", unitId=unit)["rows"], [], "serial is on loan after reversal")
    expect_balance(case, item, f.a, "0", outstanding="1")
    case.mutate("/settlements", settle(loan, member, f.b, unit=unit))
    rows = case.get("/holdings", unitId=unit)["rows"]
    case.equal([(Key.wire(row), row["qty"]) for row in rows], [(Key.wire(destination), "1")],
               "one exact tagged position after settlement")
    review = count_preview(case, count_id, [f.b], [observation(destination, "1")])
    case.posted(confirm(case, review), kind="count", effects=(), places=(f.b,))


def custody_workflows(case):
    for seed in SEEDS:
        for cohort in range(WORKFLOW_COHORTS):
            f = case.fixture(f"-{seed}-{cohort}")
            plan = workflow(seed, cohort)
            try:
                fungible_workflow(case, f, plan)
                serial_workflow(case, f, plan)
            except (AssertionError, ValueError) as error:
                raise AssertionError(f"seed={seed}, custody history={cohort}, plan={plan}: {error}") from error
    case.reconcile()
