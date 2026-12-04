"""Independent effective-order fold. Quantities are integers in millionths."""

from collections import Counter, defaultdict
from dataclasses import dataclass, field, replace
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
    outcome: str


@dataclass(frozen=True)
class Use:
    effect: int
    arrival: int
    qty: int
    reverses: int | None = None


@dataclass(frozen=True)
class Recovery:
    unit: str
    source: int
    loan: str | None
    origin: str
    destination: str
    state: str


@dataclass(frozen=True)
class Event:
    id: int
    at: datetime
    stock: tuple[Stock, ...] = ()
    loans: tuple[Obligation, ...] = ()
    uses: tuple[Use, ...] = ()
    kind: str = ""
    original: int | None = None
    opening_room: str | None = None
    opening_places: frozenset[str] = frozenset()
    loss_keys: tuple[Key, ...] = ()
    recovery: Recovery | None = None
    places: frozenset[str] = frozenset()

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


@dataclass(frozen=True)
class Custody:
    position: Key | str | None = None
    origin: str | None = None
    exit_event: int | None = None
    loan: str | None = None
    opening_room: str | None = None
    recoverable: bool = False
    recovery_source: int | None = None


def check_reversal(event, original):
    require(original is not None and original.id < event.id and original.kind not in
            ("count", "reverse", "provenance"), f"invalid inverse source at event {event.id}")
    require(Counter((leg.key, leg.qty) for leg in event.stock)
            == Counter((leg.key, -leg.qty) for leg in original.stock)
            and Counter((leg.id, leg.qty) for leg in event.loans)
            == Counter((leg.id, -leg.qty) for leg in original.loans),
            f"reverse {event.id} is not the exact inverse")


def recovered_custody(event, prior, credit, definitions, outstanding):
    row = event.recovery
    on_loan = isinstance(prior.position, str)
    if on_loan:
        loan = definitions[prior.position]
        expected_source = prior.recovery_source or loan.checkout
        origin, state, allocation = loan.key.place, "on_loan", loan.id
        expected_loan = (Obligation(loan.id, -MICRO, "recovered_by_staff"),)
    else:
        require(prior.position is None and prior.recoverable, "recovery has no lost custody")
        expected_source = prior.recovery_source or prior.exit_event
        origin, state, allocation = prior.origin, "lost", prior.loan
        expected_loan = ()
        if allocation is not None:
            require(outstanding[allocation] == 0, "recovery did not preserve a settled loss")
    require(row == Recovery(credit.unit, expected_source, allocation, origin, credit.place, state)
            and event.original == expected_source and expected_source < event.id,
            f"recovery {event.id} disagrees with the source custody")
    require(len(event.stock) == 1 and event.stock[0].qty == MICRO and event.loans == expected_loan
            and event.places == {origin, credit.place},
            f"recovery {event.id} has incorrect physical, loan or scope effects")
    return Custody(credit)


def serial_transition(event, original, unit, prior, position, legs, changes, transitions, definitions,
                      outstanding, seen):
    before = prior.position
    invalid = f"illegal serial custody transition for {unit}, event {event.id}"
    expected_stock = []
    expected_loan = []
    for where, qty in ((before, -MICRO), (position, MICRO)):
        if isinstance(where, Key):
            expected_stock.append((where, qty))
        elif where is not None:
            expected_loan.append((where, qty))
    require(before != position and Counter((leg.key, leg.qty) for leg in legs) == Counter(expected_stock)
            and Counter((leg.id, leg.qty) for leg in changes) == Counter(expected_loan), invalid)

    if event.kind == "reverse":
        original_transition = transitions.get((event.original, unit))
        require(original_transition is not None, invalid)
        restore, replaced = original_transition
        # Intervening operations may have been undone. Compare the restored custody,
        # retaining loss lineage when there is no active holding or loan to compare.
        require(position == restore.position and before == replaced.position
                and (before is not None or replace(prior, recovery_source=None) == replaced), invalid)
        if original.kind == "custody_recovery":
            return replace(restore, recovery_source=event.id)
        return restore
    if event.kind == "custody_recovery":
        require(isinstance(position, Key), invalid)
        return recovered_custody(event, prior, position, definitions, outstanding)
    if before is None and isinstance(position, Key):
        if event.kind == "opening":
            require(event.opening_room is not None and position.place in event.opening_places
                    and (not seen or prior.opening_room == event.opening_room), invalid)
        else:
            require(event.kind in ("receipt", "count", "correction") and prior.exit_event is None
                    and (event.kind != "count" or not seen), invalid)
        return Custody(position)
    if isinstance(before, Key) and isinstance(position, Key):
        if event.kind == "opening":
            require(event.opening_room is not None
                    and {before.place, position.place} <= event.opening_places, invalid)
        elif event.kind == "transfer":
            require(before.place != position.place and before.condition == position.condition, invalid)
        else:
            require({"damage": ("fit", "damaged"), "repair": ("damaged", "fit")}.get(event.kind)
                    == (before.condition, position.condition), invalid)
        return Custody(position)
    if isinstance(before, Key) and isinstance(position, str):
        require(event.kind == "checkout" and changes[0].outcome == "checkout"
                and definitions[position].key == before, invalid)
        return Custody(position)
    if isinstance(before, str):
        require(event.kind == "settle", invalid)
        if position is None:
            require(changes[0].outcome == "lost", invalid)
            return Custody(origin=definitions[before].key.place, exit_event=event.id,
                           loan=before, recoverable=True)
        require(isinstance(position, Key)
                and {"returned": "fit", "damaged": "damaged"}.get(changes[0].outcome) == position.condition,
                invalid)
        return Custody(position)
    require(isinstance(before, Key) and position is None, invalid)
    if event.kind == "opening":
        require(event.opening_room is not None and before.place in event.opening_places, invalid)
        return Custody(origin=before.place, exit_event=event.id, opening_room=event.opening_room)
    require(event.kind in ("issue", "count", "correction"), invalid)
    return Custody(origin=before.place, exit_event=event.id,
                   recoverable=event.kind == "issue" and before in event.loss_keys)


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
    custody = {}
    transitions = {}
    processed = {}
    reversed_events = set()
    for event in events:
        original = processed.get(event.original)
        if event.kind == "reverse":
            check_reversal(event, original)
            require(event.original not in reversed_events, f"duplicate inverse of event {event.original}")
            reversed_events.add(event.original)
        require((event.recovery is not None) == (event.kind == "custody_recovery"),
                f"missing or misplaced custody recovery row at event {event.id}")
        if event.recovery is not None:
            require(len(event.stock) == 1 and event.stock[0].key.unit == event.recovery.unit,
                    f"wrong serial recovery credit at event {event.id}")
        if event.kind == "provenance":
            require(not event.stock and not event.loans, f"provenance {event.id} changed quantities")
        stock = Counter()
        outstanding = Counter()
        consumption = Counter()
        serial_stock = defaultdict(list)
        serial_loans = defaultdict(list)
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
            if leg.key.unit is not None:
                serial_stock[leg.key.unit].append(leg)
            if leg.id is not None:
                require(leg.id not in effects, f"duplicate stock delta {leg.id}")
                effects[leg.id] = event.order, leg, event.id
        for leg in event.loans:
            require(leg.id in definitions, f"unknown loan {leg.id}")
            definition = definitions[leg.id]
            if definition.key.unit is not None:
                serial_loans[definition.key.unit].append(leg)
            if event.kind == "checkout":
                require(leg.outcome == "checkout" and definition.checkout == event.id
                        and leg.qty == definition.lent, f"loan {leg.id} checkout mismatch")
            elif event.kind == "reverse":
                require(leg.outcome == "reverse", f"loan {leg.id} inverse outcome mismatch")
            else:
                outcomes = {"settle": ("returned", "damaged", "lost"),
                            "custody_recovery": ("recovered_by_staff",)}
                require(leg.outcome in outcomes.get(event.kind, ()) and leg.qty < 0,
                        f"loan {leg.id} has incorrect outcome at event {event.id}")
                require(definition.checkout in processed, f"loan {leg.id} has no prior checkout")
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
        for arrival, qty in consumption.items():
            result.consumed[arrival] += qty
            require(0 <= result.consumed[arrival] <= effects[arrival][1].qty,
                    f"bad damage consumption prefix at event {event.id}, arrival {arrival}")
        bound = ordinal(event.at, event.id)
        for unit in sorted(serial_stock.keys() | serial_loans.keys()):
            require(len(current[unit]) <= 1, f"simultaneous serial custody for {unit}, event {event.id}")
            position = next(iter(current[unit]), None)
            previous = custody.get(unit, Custody())
            custody[unit] = serial_transition(event, original, unit, previous, position, serial_stock[unit],
                                              serial_loans[unit], transitions, definitions, result.loans,
                                              unit in custody)
            transitions[event.id, unit] = previous, custody[unit]
            prior = opened.pop(unit, None)
            if prior is not None:
                result.intervals.append(prior._replace(end=event.id, upper=bound))
            if position is not None:
                opened[unit] = Interval(unit, position, event.id, None, bound, None)
        processed[event.id] = event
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
