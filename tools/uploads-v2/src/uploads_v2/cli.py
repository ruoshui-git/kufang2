"""Command-line interface for the S3 uploads wrapper."""

from __future__ import annotations

import argparse
import csv
import os
import sys
import tempfile
import zipfile
from collections.abc import Sequence
from pathlib import Path

from .client import (
    ENV_TOKEN,
    APIError,
    IntakeClient,
    TransportError,
    UnknownOutcome,
    accepted_result,
    credentials,
    make_request,
    plan_bundle,
    preview_bundle,
    send_apply,
)
from .model import (
    MAX_BODY,
    InputError,
    Object,
    canonical,
    digest,
    ident,
    integer,
    object_,
    parse,
    read_object,
    records,
    review_digest,
)
from .planner import plan_batch
from .reconcile import reconcile
from .snapshot import build_snapshot
from .source import load_inputs, read_limited, register_rows
from .transaction import normalize_transaction, operation_digests


def parser() -> argparse.ArgumentParser:
    root = argparse.ArgumentParser(prog="kufang-uploads-v2")
    root.add_argument(
        "--config-file", type=Path, help="read KUFANG_V2_BASE_URL and KUFANG_V2_TOKEN"
    )
    commands = root.add_subparsers(dest="command", required=True)
    snapshot = commands.add_parser(
        "snapshot", help="build an offline current-state seed for private review"
    )
    snapshot.add_argument("--uploads-root", type=Path, required=True)
    snapshot.add_argument(
        "--register", type=Path, help="defaults to the uploads master register"
    )
    snapshot.add_argument(
        "--catalog", type=Path, required=True, help="current catalog export JSON"
    )
    snapshot.add_argument(
        "--projection",
        type=Path,
        required=True,
        help="current initial-count snapshot.json with its sibling verify.json",
    )
    snapshot.add_argument(
        "--reconciliation",
        type=Path,
        required=True,
        help="reconciliation for the selected register and catalog",
    )
    snapshot.add_argument("--photo-store", type=Path, required=True)
    snapshot.add_argument(
        "--accept-projected-media",
        action="store_true",
        help="acknowledge projected media whose identity the current export cannot establish",
    )
    snapshot.add_argument(
        "--media-archive",
        type=Path,
        action="append",
        default=[],
        help="additional local media tree, repeat as needed",
    )
    snapshot.add_argument(
        "--history-review",
        type=Path,
        help="private JSON mapping historical batch references to reviewed relative file paths",
    )
    snapshot.add_argument(
        "--out",
        dest="directory",
        type=Path,
        required=True,
        help="new private seed directory",
    )
    snapshot.set_defaults(out=None)

    plan = commands.add_parser(
        "plan", help="build a plan from reviewed local uploads and guarded basis"
    )
    plan.add_argument(
        "--batch",
        type=Path,
        required=True,
        help="batch directory containing batch.json",
    )
    plan.add_argument(
        "--register", type=Path, required=True, help="uploads register CSV"
    )
    plan.add_argument(
        "--mapping",
        type=Path,
        required=True,
        help="reviewed identity/scope mapping JSON",
    )
    plan.add_argument(
        "--version", type=int, required=True, help="positive plan version"
    )
    plan.add_argument("--part-ref", help="stable independently reviewed part identity")
    plan.add_argument(
        "--photo-store", type=Path, help="local content-addressed uploads photo store"
    )
    plan.add_argument(
        "--basis-file", type=Path, help="verified offline intake basis JSON"
    )

    transaction_basis = commands.add_parser(
        "transaction-basis", help="fetch exact room and place pins for a live plan"
    )
    transaction_basis.add_argument("--selection-file", type=Path, required=True)
    transaction = commands.add_parser(
        "plan-transaction",
        help="bind reviewed native operations to explicit live basis",
    )
    transaction.add_argument("--input-file", type=Path, required=True)
    transaction.add_argument("--basis-file", type=Path, required=True)
    transaction_reconcile = commands.add_parser(
        "reconcile-transaction",
        help="verify a committed live result against its approved plan",
    )
    transaction_reconcile.add_argument("--plan-file", type=Path, required=True)
    transaction_reconcile.add_argument("--accepted", type=Path, required=True)

    preview = commands.add_parser("preview", help="read-only preview of the saved plan")
    preview.add_argument("--plan-file", type=Path, required=True)

    apply = commands.add_parser(
        "apply", help="submit an approved plan or recover the exact saved request"
    )
    apply.add_argument("--plan-file", type=Path)
    apply.add_argument("--preview-file", type=Path)
    apply.add_argument("--approval-file", type=Path)
    apply.add_argument(
        "--artifact-file",
        type=Path,
        help="external reviewed bytes to hash instead of the attestation",
    )
    apply.add_argument(
        "--request-out",
        type=Path,
        help="new private file for the exact apply envelope and key",
    )
    apply.add_argument(
        "--request",
        type=Path,
        help="existing saved apply envelope and key for recovery",
    )
    apply.add_argument(
        "--replay",
        action="store_true",
        help="POST the exact saved request even if it is already accepted",
    )
    apply.add_argument(
        "--stage-evidence",
        action="store_true",
        help="stage approved bytes from --plan-file",
    )

    status = commands.add_parser("status", help="look up an accepted plan version")
    status.add_argument("--plan-id", required=True)
    status.add_argument("--version", type=int, required=True)

    summary = commands.add_parser(
        "reconcile", help="aggregate exact stock and observation discrepancies"
    )
    summary.add_argument("--register", type=Path, required=True)
    summary.add_argument("--mapping", type=Path, required=True)
    summary.add_argument(
        "--accepted",
        type=Path,
        action="append",
        default=[],
        help="accepted apply/status result JSON, repeat for multiple batches",
    )
    summary.add_argument(
        "--basis-file", type=Path, help="verified offline intake basis JSON"
    )

    for command in (
        plan,
        preview,
        apply,
        status,
        summary,
        transaction_basis,
        transaction,
        transaction_reconcile,
    ):
        command.add_argument(
            "--out", type=Path, help="write private JSON to this path instead of stdout"
        )
    return root


def private_write(path: Path, content: bytes, *, exclusive: bool = False) -> None:
    handle = tempfile.NamedTemporaryFile(
        prefix=".uploads-v2-", dir=path.parent, delete=False
    )
    temporary = Path(handle.name)
    try:
        with handle:
            handle.write(content)
            handle.flush()
            os.fsync(handle.fileno())
        if exclusive:
            os.link(temporary, path)
        else:
            os.replace(temporary, path)
        descriptor = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
        try:
            os.fsync(descriptor)
        finally:
            os.close(descriptor)
    finally:
        temporary.unlink(missing_ok=True)


def secret_bytes(token: str) -> bytes:
    return token.encode("utf-8", errors="ignore")


def checked_output(value: Object, token: str) -> bytes:
    output = canonical(value) + b"\n"
    if token and secret_bytes(token) in output:
        raise InputError("output contains the intake credential", "INVALID_OUTPUT")
    return output


def write_output(value: Object, destination: Path | None, token: str) -> None:
    data = checked_output(value, token)
    if destination is None:
        sys.stdout.buffer.write(data)
    else:
        private_write(destination, data)


def basis_from(path: Path) -> Object:
    data = read_object(path)
    return data.get("data", data)


def run(
    args: argparse.Namespace, client: IntakeClient | None, token: str
) -> tuple[Object, int]:
    if args.command == "snapshot":
        return build_snapshot(
            uploads=args.uploads_root,
            register=args.register,
            catalog=args.catalog,
            projection=args.projection,
            reconciliation=args.reconciliation,
            store=args.photo_store,
            archives=args.media_archive,
            history=args.history_review,
            output=args.directory,
            accept_projected_media=args.accept_projected_media,
        ), 0

    if args.command == "plan":
        inputs = load_inputs(args.batch, args.register, args.mapping, args.photo_store)
        basis = basis_from(args.basis_file) if args.basis_file else None
        return plan_batch(inputs, args.version, args.part_ref, client, basis), 0

    if args.command == "reconcile":
        basis = basis_from(args.basis_file) if args.basis_file else None
        result = reconcile(
            register_rows(args.register.read_bytes()),
            read_object(args.mapping),
            [read_object(path) for path in args.accepted],
            client,
            basis,
        )
        return result, 0 if result["matched"] else 3

    if args.command == "reconcile-transaction":
        plan, review = plan_bundle(read_object(args.plan_file))
        if plan["schemaVersion"] != 2:
            raise InputError(
                "transaction reconciliation requires an explicit live plan"
            )
        accepted = read_object(args.accepted)
        result = accepted_result(
            object_(accepted.get("data", accepted), "accepted live result"),
            plan,
            review,
        )
        return {
            "matched": True,
            "planId": result["planId"],
            "version": result["version"],
            "operationIds": [row["id"] for row in result["operations"]],
            "placeIds": [row["placeId"] for row in plan["placeBasis"]],
            "roomIds": [row["roomId"] for row in plan["roomBasis"]],
            "observationIds": [row["id"] for row in result["observations"]],
        }, 0

    assert client is not None
    if args.command == "transaction-basis":
        selection = read_object(args.selection_file)
        if selection.get("schemaVersion") != 2:
            raise InputError("transaction basis requires explicit schemaVersion 2")
        return {"data": client.basis(selection)}, 0
    if args.command == "plan-transaction":
        bundle = read_object(args.input_file)
        plan = object_(bundle.get("plan"), "explicit live operation input")
        basis = basis_from(args.basis_file)
        if "roomBasis" in plan or "placeBasis" in plan:
            raise InputError(
                "live operation input takes its room and place pins from --basis-file"
            )
        plan = normalize_transaction(
            {
                **plan,
                "roomBasis": [
                    {key: row[key] for key in ("roomId", "expectedRevision")}
                    for row in records(basis.get("roomBasis"), "live room basis")
                ],
                "placeBasis": records(basis.get("placeBasis"), "live place basis"),
            }
        )
        if any(row["basisDigest"] is not None for row in plan["operations"]):
            raise InputError(
                "build live plans from unbound operations and review this basis"
            )
        proposal = client.preview(plan)
        if (
            proposal.get("reviewDigest") is not None
            or proposal.get("skips") != plan["skips"]
        ):
            raise InputError(
                "server preview disagrees with the live input", "REVIEW_REQUIRED"
            )
        if any(
            row.get("basisDigest") is None
            for row in records(proposal.get("operations"), "operation proposals")
        ):
            return {"data": proposal}, 1
        for row, value in zip(
            plan["operations"],
            operation_digests(plan, proposal, proposals=True),
            strict=True,
        ):
            row["basisDigest"] = value
        return {**bundle, "plan": plan, "reviewDigest": review_digest(plan)}, 0

    if args.command == "preview":
        return preview_bundle(client, read_object(args.plan_file)), 0

    if args.command == "status":
        plan_id = ident(args.plan_id, "plan ID")
        version = integer(args.version, "plan version", 1)
        result = client.status(plan_id, version)
        if result.get("planId") != plan_id or result.get("version") != version:
            raise TransportError("status response belongs to a different plan version")
        digest(result.get("reviewDigest"), "accepted plan digest")
        return {"data": result}, 0

    if args.out is not None:
        for path in (
            args.plan_file,
            args.preview_file,
            args.approval_file,
            args.artifact_file,
            args.request_out,
            args.request,
        ):
            if path is not None and args.out.resolve() == path.resolve():
                raise InputError(
                    "apply result output must be separate from the reviewed and recovery files"
                )
    if args.replay and (args.request is None or args.stage_evidence):
        raise InputError(
            "--replay requires a saved --request and does not stage evidence"
        )
    if args.stage_evidence and args.plan_file is None:
        raise InputError("staging requires the reviewed --plan-file")
    bundle = read_object(args.plan_file) if args.plan_file else None
    if args.request is not None:
        if (
            args.preview_file
            or args.approval_file
            or args.artifact_file
            or args.request_out
        ):
            raise InputError(
                "recovery takes the saved --request and its optional evidence bundle"
            )
        request = read_object(args.request)
    else:
        if not (
            bundle is not None
            and args.preview_file
            and args.approval_file
            and args.request_out
        ):
            raise InputError(
                "apply needs --plan-file, --preview-file, --approval-file and --request-out"
            )
        preview_bytes = read_limited(args.preview_file, 2 * MAX_BODY)
        artifact = None
        if args.artifact_file is not None:
            artifact = (
                preview_bytes
                if args.artifact_file.resolve() == args.preview_file.resolve()
                else read_limited(args.artifact_file, 2 * MAX_BODY)
            )
        request = make_request(
            bundle,
            object_(parse(preview_bytes), "preview report"),
            read_limited(args.approval_file),
            artifact,
        )
        private_write(args.request_out, checked_output(request, token), exclusive=True)
    return send_apply(
        client,
        request,
        recovery=args.request is not None and not args.replay,
        stage_bundle=bundle if args.stage_evidence else None,
    ), 0


def main(argv: Sequence[str] | None = None) -> int:
    args = parser().parse_args(argv)
    token = os.getenv(ENV_TOKEN, "")
    try:
        if args.command in ("snapshot", "reconcile-transaction"):
            client = None
        else:
            url, token = credentials(args.config_file)
            local_basis = (
                args.command in ("plan", "reconcile") and args.basis_file is not None
            )
            client = None if local_basis else IntakeClient(url, token)
        result, status = run(args, client, token)
    except APIError as exc:
        result = {"error": {"code": exc.code, "field": exc.field, "status": exc.status}}
        status = (
            4
            if args.command == "status" and (exc.status, exc.code) == (404, "NOT_FOUND")
            else 1
        )
    except UnknownOutcome:
        result = {
            "error": {
                "code": "APPLY_OUTCOME_UNKNOWN",
                "field": None,
                "message": "Use status or recover with the saved exact request.",
            }
        }
        status = 5
    except TransportError:
        result = {
            "error": {
                "code": "TRANSPORT_ERROR",
                "field": None,
                "message": "Intake transport failed or the response was invalid.",
            }
        }
        status = 1
    except InputError as exc:
        message = str(exc)
        if token and token in message:
            message = "Input or output validation failed."
        result, status = (
            {"error": {"code": exc.code, "field": None, "message": message}},
            1,
        )
    except FileExistsError:
        if args.command == "snapshot":
            result = {
                "error": {
                    "code": "SNAPSHOT_OUTPUT_EXISTS",
                    "field": None,
                    "message": "Select a new private snapshot directory.",
                }
            }
        else:
            result = {
                "error": {
                    "code": "REQUEST_FILE_EXISTS",
                    "field": None,
                    "message": "Recover using the saved --request.",
                }
            }
        status = 1
    except (
        OSError,
        UnicodeError,
        KeyError,
        ValueError,
        TypeError,
        AttributeError,
        IndexError,
        RecursionError,
        csv.Error,
        zipfile.BadZipFile,
    ):
        result, status = (
            {
                "error": {
                    "code": "INVALID_INPUT",
                    "field": None,
                    "message": "Could not read or validate a local input.",
                }
            },
            1,
        )
    try:
        write_output(result, args.out, token)
    except (OSError, InputError):
        sys.stderr.write("Could not write the intake JSON result.\n")
        return 1
    return status


if __name__ == "__main__":
    raise SystemExit(main())
