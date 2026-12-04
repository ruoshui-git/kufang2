"""Repeatable command histories with outcomes derived from a pure model."""

import random
from collections import Counter

from .commands import confirm, count_preview, effects, expect_balance, issue, move, observation, receipt, time_at
from .oracle import Event, Key, Stock, StockModel, fold, minor
from .wire import CLOCK, instant

SEEDS = (101, 206, 313, 1017)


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
