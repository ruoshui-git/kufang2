"""Repeatable command histories with outcomes derived from a pure model."""

import random
from collections import Counter
from dataclasses import dataclass

from .commands import (checkout, condition_move, confirm, correction, count_preview, effects, expect_balance,
                       issue, move, observation, receipt, settle, time_at)
from .oracle import Event, Key, Loan, Obligation, Stock, StockModel, Use, fold, minor, quantity
from .wire import CLOCK, instant

SEEDS = (101, 206, 313, 1017)
WORKFLOW_COHORTS = 2
STOCK_CUTOFFS = (time_at(-10), time_at(-5), CLOCK)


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
        when = rng.choice((CLOCK, CLOCK, STOCK_CUTOFFS[1], STOCK_CUTOFFS[0]))
        raw = {"receipt": ((source, amount),), "issue": ((source, -amount),),
               "transfer": ((source, -amount), (target, amount))}[kind]
        event = Event(serial, instant(when), tuple(Stock(k, minor(qty)) for k, qty in raw), kind=kind)
        yield event, source, target, str(amount), when


def observed_cutoffs(seen, when):
    seen.add(when)
    return sorted(seen)


def check_stock_prefix(case, item, projection, when):
    expected = Counter((key, qty) for key, qty in projection.stock.items() if qty)
    page = case.get("/holdings", itemId=item, asOf=when)
    case.equal(page["nextCursor"], None, f"complete stock prefix at {when}")
    actual = Counter((Key.wire(row), minor(row["qty"])) for row in page["rows"])
    case.equal(actual, expected, f"stock prefix at {when}")


def stock_history(case, seed, cohort, keys):
    item = keys[0].item
    model = StockModel()
    cutoffs = {CLOCK}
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
            for cutoff in observed_cutoffs(cutoffs, when):
                check_stock_prefix(case, item, fold(model.events, as_of=instant(cutoff)), cutoff)
        except (AssertionError, ValueError) as error:
            raise AssertionError(f"seed={seed}, history={cohort}, step={event.id}: {error}") from error
    for cutoff in sorted(set(STOCK_CUTOFFS) - cutoffs):
        check_stock_prefix(case, item, fold(model.events, as_of=instant(cutoff)), cutoff)


def run(case):
    f = case.fixture()
    for seed in SEEDS:
        for cohort in range(32):
            item = f.item(seed * 100 + cohort)
            stock_history(case, seed, cohort, (Key(f.a, item), Key(f.b, item)))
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


class CustodyHistory:
    def __init__(self, case, origin, loan_id, lent):
        self.case = case
        self.loan = Loan(loan_id, Key.wire(origin), minor(lent), checkout=2)
        self.events = []
        self.event_ids = {}
        self.cutoffs = {CLOCK}
        self.places = set()

    def posted(self, posted, kind, places, physical=(), *, when=CLOCK, original=None, loan_change=None):
        event_id = self.case.posted(posted, kind=kind, effects=physical, effective=when, original=original,
                                    places=places)
        index = len(self.events) + 1
        legs = tuple(Stock(key, qty, 10 * index + offset) for offset, (key, qty) in enumerate(physical))
        # In each plan a damaged debit has exactly one earlier arrival on its holding key.
        uses = []
        for leg in legs:
            if leg.key.condition == "damaged" and leg.qty < 0:
                source, = (credit for event in self.events for credit in event.stock
                           if credit.key == leg.key and credit.qty > 0)
                uses.append(Use(leg.id, source.id, -leg.qty))
        obligations = ()
        if loan_change is not None:
            qty, outcome = loan_change
            obligations = (Obligation(self.loan.id, minor(qty), outcome),)
            with self.case.db.snapshot():
                rows = self.case.db.rows(
                    "SELECT loan_allocation_id::text AS id,qty,outcome FROM loan_delta WHERE event_id=%s", (event_id,)
                )
            self.case.equal(rows, [{"id": self.loan.id, "qty": qty, "outcome": outcome}], "exact generated loan effect")
        self.events.append(Event(index, instant(when), legs, obligations, tuple(uses), kind=kind,
                                 original=self.event_ids.get(original), places=frozenset(places)))
        self.event_ids[event_id] = index
        self.check_after(when, places)
        return event_id

    def check_after(self, when, places):
        self.places.update(places)
        for cutoff in observed_cutoffs(self.cutoffs, when):
            model = fold(self.events, (self.loan,), as_of=instant(cutoff))
            check_stock_prefix(self.case, self.loan.key.item, model, cutoff)
            amounts = Counter()
            for key, qty in model.stock.items():
                amounts[key.place, key.condition] += qty
            for place in sorted(self.places):
                outstanding = model.loans[self.loan.id] if place == self.loan.key.place else 0
                try:
                    expect_balance(self.case, self.loan.key.item, place, quantity(amounts[place, "fit"]), asOf=cutoff,
                                   damaged=quantity(amounts[place, "damaged"]), outstanding=quantity(outstanding))
                except AssertionError as error:
                    raise AssertionError(f"balance prefix at {cutoff} in {place}: {error}") from error


def fungible_workflow(case, f, plan):
    item = f.item()
    loan, member = f.id("loan", 0), f.members[0]
    fit = f.stock_key(item)
    damaged = fit | {"condition": "damaged"}
    returned_condition = "damaged" if plan.damaged_return else "fit"
    returned = f.stock_key(item, place=f.b, condition=returned_condition)
    outcome = "damaged" if plan.damaged_return else "returned"
    initial = plan.lent + plan.damage + 1
    history = CustodyHistory(case, fit, loan, plan.lent)
    origin, both = (f.a,), (f.a, f.b)
    history.posted(case.mutate("/receipts", receipt(item, f.a, str(initial), when=time_at(-20))),
                   "receipt", origin, effects((fit, initial)), when=time_at(-20))
    history.posted(case.mutate("/loans", checkout(item, f.a, member, loan, str(plan.lent), when=time_at(-19))),
                   "checkout", origin, effects((fit, -plan.lent)), when=time_at(-19),
                   loan_change=(plan.lent, "checkout"))
    settled = history.posted(
        case.mutate("/settlements", settle(loan, member, f.b, str(plan.partial), outcome=outcome, when=time_at(-18))),
        "settle", both, effects((returned, plan.partial)), when=time_at(-18), loan_change=(-plan.partial, outcome),
    )
    case.mutate("/settlements", settle(loan, member, f.b, str(plan.lent)), status=409,
                code="LOAN_REMAINDER", field="/lines/0")
    history.check_after(CLOCK, both)
    history.posted(case.mutate(f"/events/{settled}/corrections", correction("reverse", time_at(-17))),
                   "reverse", both, effects((returned, -plan.partial)), when=time_at(-17), original=settled,
                   loan_change=(plan.partial, "reverse"))

    # Record the damage late so it rewrites the already-observed checkout and settlement prefixes.
    damaged_at = time_at(-20, microseconds=1)
    arrival = history.posted(case.mutate("/damage", condition_move(item, f.a, f.a, str(plan.damage), when=damaged_at)),
                             "damage", origin, effects((fit, -plan.damage), (damaged, plan.damage)), when=damaged_at)
    credit, = [row for row in case.db.effect(arrival) if row["qty"] > 0]
    sources = [{"deltaId": str(credit["id"]), "qty": str(plan.repaired)}]
    repair = case.mutate("/repairs", condition_move(item, f.a, f.a, str(plan.repaired), uses=sources,
                                                    when=time_at(-15)))
    history.posted(repair, "repair", origin, effects((damaged, -plan.repaired), (fit, plan.repaired)),
                   when=time_at(-15))
    observed = initial - plan.lent - plan.damage + plan.repaired + plan.count_difference
    review = count_preview(case, f.id("count", 0), [f.a], [observation(fit, str(observed))])
    history.check_after(CLOCK, origin)
    delta = effects((fit, plan.count_difference)) if plan.count_difference else ()
    history.posted(confirm(case, review), "count", origin, delta)


def serial_workflow(case, f, plan):
    item = f.item(1, tracking="serial")
    unit, loan, member = f.unit(item, 0), f.id("loan", 1), f.members[0]
    origin = f.stock_key(item, unit=unit)
    destination = f.stock_key(item, place=f.b, unit=unit)
    returned = destination | {"condition": "damaged" if plan.damaged_return else "fit"}
    outcome = "damaged" if plan.damaged_return else "returned"
    history = CustodyHistory(case, origin, loan, 1)
    source, target, both = (f.a,), (f.b,), (f.a, f.b)
    history.posted(case.mutate("/receipts", receipt(item, f.a, unit=unit)), "receipt", source, effects((origin, "1")))
    history.posted(case.mutate("/loans", checkout(item, f.a, member, loan, unit=unit)),
                   "checkout", source, effects((origin, "-1")), loan_change=(1, "checkout"))
    count_id = f.id("count", 1)
    case.mutate("/counts", {"id": count_id, "placeIds": [f.b], "observations": [observation(returned, "1")]},
                status=409, code="DEPENDENCY", field="/observations/0")
    history.check_after(CLOCK, target)
    settled = history.posted(case.mutate("/settlements", settle(loan, member, f.b, outcome=outcome, unit=unit)),
                             "settle", both, effects((returned, "1")), loan_change=(-1, outcome))
    history.posted(case.mutate(f"/events/{settled}/corrections", correction("reverse")),
                   "reverse", both, effects((returned, "-1")), original=settled, loan_change=(1, "reverse"))
    case.equal(case.get("/holdings", unitId=unit)["rows"], [], "serial is on loan after reversal")
    history.posted(case.mutate("/settlements", settle(loan, member, f.b, unit=unit)),
                   "settle", both, effects((destination, "1")), loan_change=(-1, "returned"))
    rows = case.get("/holdings", unitId=unit)["rows"]
    case.equal([(Key.wire(row), row["qty"]) for row in rows], [(Key.wire(destination), "1")],
               "one exact tagged position after settlement")
    review = count_preview(case, count_id, [f.b], [observation(destination, "1")])
    history.check_after(CLOCK, target)
    history.posted(confirm(case, review), "count", target)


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
