import hashlib
from collections.abc import Iterable, Sequence
from typing import Any
from uuid import UUID

from django.db import connection
from psycopg.types.json import Jsonb

Row = dict[str, Any]


def _uuid(value: Any) -> Any:
    if isinstance(value, UUID):
        return str(value)
    if isinstance(value, list):
        return [_uuid(element) for element in value]
    return value


def rows(sql: str, args: Sequence[Any] = ()) -> list[Row]:
    with connection.cursor() as cursor:
        cursor.execute(sql, args)
        names = [col.name for col in cursor.description]
        return [dict(zip(names, map(_uuid, row), strict=True)) for row in cursor.fetchall()]


def one(sql: str, args: Sequence[Any] = ()) -> Row | None:
    results = rows(sql, args)
    return results[0] if results else None


def value(sql: str, args: Sequence[Any] = ()) -> Any:
    row = one(sql, args)
    return next(iter(row.values())) if row else None


def run(sql: str, args: Sequence[Any] = ()) -> None:
    with connection.cursor() as cursor:
        cursor.execute(sql, args)


def many(sql: str, args: Iterable[Sequence[Any]]) -> None:
    values = list(args)
    if values:
        with connection.cursor() as cursor:
            cursor.executemany(sql, values)


def advisory(namespace: str, key: str, *, shared: bool = False) -> None:
    digest = hashlib.sha256(f"{namespace}\0{key}".encode()).digest()
    lock_id = int.from_bytes(digest[:8], "big", signed=True)
    function = "pg_advisory_xact_lock_shared" if shared else "pg_advisory_xact_lock"
    run(f"SELECT {function}(%s::bigint)", (lock_id,))


def insert(table: str, values: Row, returning: str | None = None) -> Any:
    # Identifiers in this helper are source constants, never wire values.
    columns = ", ".join(values)
    params = ", ".join(["%s"] * len(values))
    sql = f"INSERT INTO {table} ({columns}) VALUES ({params})"
    if returning:
        return value(f"{sql} RETURNING {returning}", tuple(values.values()))
    run(sql, tuple(values.values()))
    return None


def jsonb(data: Any) -> Jsonb:
    return Jsonb(data)
