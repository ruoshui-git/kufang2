"""Independent effective-order fold. Quantities are integers in millionths."""

from collections import Counter, defaultdict
from dataclasses import dataclass, field
from datetime import datetime, timezone
from decimal import Decimal
from fractions import Fraction
from typing import NamedTuple

from .wire import decimal_input, decimal_text

MICRO = 10**6
EPOCH = datetime(1970, 1, 1, tzinfo=timezone.utc)


class Violation(ValueError):
    pass


def require(predicate, message):
    if not predicate:
        raise Violation(message)


def minor(qty):
    scaled = Fraction(qty) * MICRO
    require(scaled.denominator == 1, f"quantity is not an exact millionth: {qty}")
    return scaled.numerator


def quantity(amount):
    whole, fraction = divmod(abs(amount), MICRO)
    text = f"{'-' if amount < 0 else ''}{whole}.{fraction:06d}"
    return decimal_text(Decimal(text))


def at_scale(qty, scale):
    return qty % 10 ** (6 - scale) == 0


def converted(entered, factor, entry_scale, base_scale):
    entered = minor(decimal_input(entered))
    exact = entered * Fraction(decimal_input(factor, factor=True))
    require(entered > 0 and at_scale(entered, entry_scale) and exact.denominator == 1
            and at_scale(exact.numerator, base_scale) and exact < 10**15 * MICRO,
            "UNREPRESENTABLE_QTY")
    return exact.numerator


def ordinal(when, event):
    elapsed = when - EPOCH
    return ((elapsed.days * 86400 + elapsed.seconds) * MICRO + elapsed.microseconds) * 10**19 + event


class Key(NamedTuple):
    place: str
    item: str
    condition: str = "fit"
    lot: str | None = None
    unit: str | None = None

    @classmethod
    def wire(cls, obj):
        return cls(obj["placeId"], obj["itemId"], obj["condition"], obj.get("lotId"), obj.get("unitId"))


@dataclass(frozen=True)
class Stock:
    key: Key
    qty: int
    id: int | None = None


@dataclass(frozen=True)
class Loan:
    id: str
    key: Key
    lent: int
    checkout: int


@dataclass(frozen=True)
class Obligation:
    id: str
    qty: int


@dataclass(frozen=True)
class Use:
    effect: int
    arrival: int
    qty: int
    reverses: int | None = None


@dataclass(frozen=True)
class Event:
    id: int
    at: datetime
    stock: tuple[Stock, ...] = ()
    loans: tuple[Obligation, ...] = ()
    uses: tuple[Use, ...] = ()
    kind: str = ""
    original: int | None = None

    @property
    def order(self):
        return self.at, self.id


class Interval(NamedTuple):
    unit: str
    position: Key | str
    start: int
    end: int | None
    lower: int
    upper: int | None


@dataclass
class Projection:
    stock: Counter = field(default_factory=Counter)
    loans: Counter = field(default_factory=Counter)
    consumed: Counter = field(default_factory=Counter)
    intervals: list[Interval] = field(default_factory=list)


def fold(events, loans=(), *, as_of=None, recorded_ids=None, validate_damage=True):
    """Group simultaneous legs before testing prefixes and custody."""
    definitions = {loan.id: loan for loan in loans}
    events = sorted((event for event in events if (as_of is None or event.at <= as_of)
                     and (recorded_ids is None or event.id in recorded_ids)), key=lambda event: event.order)
    require(len({event.id for event in events}) == len(events), "duplicate event identity")
    result = Projection()
    effects = {}
    original_uses = {}
    restores = set()
    current = defaultdict(set)
    opened = {}
    for event in events:
        stock = Counter()
        outstanding = Counter()
        consumption = Counter()
        touched = set()
        same_event = {leg.id: leg for leg in event.stock if leg.id is not None}
        if validate_damage:
            by_effect = defaultdict(list)
            for use in event.uses:
                by_effect[use.effect].append(use)
                require(use.effect in same_event, f"use references different event {use.effect}")
            for leg in event.stock:
                uses = by_effect[leg.id]
                if leg.key.condition != "damaged":
                    require(not uses, "fit leg carries damaged uses")
                elif leg.qty < 0:
                    require(sum(use.qty for use in uses) == -leg.qty and all(use.qty > 0 for use in uses),
                            f"damaged debit {leg.id} has no exact sources")
                elif uses:
                    require(sum(use.qty for use in uses) == -leg.qty and all(use.qty < 0 for use in uses),
                            f"damaged restoration {leg.id} has incorrect uses")
                    restores.add(leg.id)
            for use in event.uses:
                require(use.arrival in effects, f"arrival {use.arrival} does not precede consumption")
                arrival_order, arrival, arrival_event = effects[use.arrival]
                require(arrival_order < event.order and arrival.key == same_event[use.effect].key
                        and arrival.qty > 0 and arrival.id not in restores,
                        f"invalid damage arrival {use.arrival}")
                if use.qty < 0:
                    old = original_uses.get((use.reverses, use.arrival))
                    require(old is not None and old[0] == -use.qty and old[1] == event.original,
                            f"incorrect debit reversal {use.effect}")
                elif event.kind == "reverse":
                    require(arrival_event == event.original and arrival.qty == use.qty,
                            f"inverse {event.id} consumed the wrong damaged credit")
                original_uses[use.effect, use.arrival] = use.qty, event.id
                consumption[use.arrival] += use.qty
        for leg in event.stock:
            stock[leg.key] += leg.qty
            if leg.id is not None:
                require(leg.id not in effects, f"duplicate stock delta {leg.id}")
                effects[leg.id] = event.order, leg, event.id
        for leg in event.loans:
            require(leg.id in definitions, f"unknown loan {leg.id}")
            definition = definitions[leg.id]
            require((definition.checkout == event.id and leg.qty == definition.lent)
                    or (definition.checkout != event.id and outstanding[leg.id] + result.loans[leg.id] > 0)
                    or event.kind == "reverse", f"loan {leg.id} has no prior checkout")
            outstanding[leg.id] += leg.qty
        for key, qty in stock.items():
            result.stock[key] += qty
            balance = result.stock[key]
            require(balance >= 0, f"negative stock prefix at event {event.id}, key {key}")
            if key.unit is not None:
                require(balance in (0, MICRO), f"serial quantity at event {event.id}")
                current[key.unit].discard(key)
                if balance:
                    current[key.unit].add(key)
                touched.add(key.unit)
        for id_, qty in outstanding.items():
            definition = definitions[id_]
            result.loans[id_] += qty
            balance = result.loans[id_]
            require(0 <= balance <= definition.lent, f"bad loan prefix at event {event.id}, loan {id_}")
            if definition.key.unit is not None:
                require(balance in (0, MICRO), f"serial loan quantity at event {event.id}")
                current[definition.key.unit].discard(id_)
                if balance:
                    current[definition.key.unit].add(id_)
                touched.add(definition.key.unit)
        for arrival, qty in consumption.items():
            result.consumed[arrival] += qty
            require(0 <= result.consumed[arrival] <= effects[arrival][1].qty,
                    f"bad damage consumption prefix at event {event.id}, arrival {arrival}")
        bound = ordinal(event.at, event.id)
        for unit in sorted(touched):
            require(len(current[unit]) <= 1, f"simultaneous serial custody for {unit}, event {event.id}")
            position = next(iter(current[unit]), None)
            prior = opened.get(unit)
            if prior is not None and prior.position == position:
                continue
            if prior is not None:
                result.intervals.append(prior._replace(end=event.id, upper=bound))
                del opened[unit]
            if position is not None:
                opened[unit] = Interval(unit, position, event.id, None, bound, None)
    result.intervals.extend(opened.values())
    return result


def check_stock(current, legs):
    """Gross demand uses the pre-event state, even for paired or cancelling legs."""
    spent = Counter()
    for index, leg in enumerate(legs):
        if leg.qty < 0:
            spent[leg.key] -= leg.qty
            if spent[leg.key] > current[leg.key]:
                return index
    return None


@dataclass(frozen=True)
class StockModel:
    events: tuple[Event, ...] = ()

    def post(self, event):
        projection = fold(self.events)
        if check_stock(projection.stock, event.stock) is not None:
            return self, "INSUFFICIENT_STOCK"
        try:
            fold((*self.events, event))
        except Violation:
            return self, "NEGATIVE_PREFIX"
        return StockModel((*self.events, event)), None


class LegacyRow(NamedTuple):
    key: Key
    effective: datetime
    created: datetime
    sequence: int
    running: int
    actual_delta: int
    cancelled: bool = False


def legacy_balance(rows, as_of):
    """Compare legacy running balances, preserving active anchors through explicit zero."""
    latest = {}
    for row in rows:
        if row.cancelled or row.effective > as_of:
            continue
        order = row.effective, row.created, row.sequence
        if row.key not in latest or order > latest[row.key][0]:
            latest[row.key] = order, row.running
    return {key: value for key, (_, value) in latest.items()}
