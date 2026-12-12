"""ERPNext item-group normalization at the uploads source boundary."""

from .model import InputError, Object

ERPNEXT_ROOT = "All Item Groups"


def check_erpnext_root(rows: dict[str, Object], parent_field: str) -> None:
    if ERPNEXT_ROOT in rows and rows[ERPNEXT_ROOT].get(parent_field) not in (None, ""):
        raise InputError("ERPNext item-group root is nested and requires review")


def category_ref(ref: str | None) -> str | None:
    return None if ref == ERPNEXT_ROOT else ref
