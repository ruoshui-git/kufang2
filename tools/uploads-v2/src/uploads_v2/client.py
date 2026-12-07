"""Bearer-authenticated client and exact intake apply recovery."""

from __future__ import annotations

import http.client
import os
import re
from dataclasses import dataclass
from datetime import UTC, datetime
from pathlib import Path
from time import sleep
from urllib.error import HTTPError, URLError
from urllib.parse import urlsplit
from urllib.request import HTTPRedirectHandler, ProxyHandler, Request, build_opener
from uuid import uuid4

from .model import (
    MAX_BODY,
    InputError,
    Object,
    canonical,
    digest,
    ident,
    instant,
    integer,
    normalize_review,
    object_,
    parse,
    records,
    review_digest,
    sha,
    string,
)
from .source import Blob, read_limited
from .transaction import check_accepted_transaction, operation_digests

ENV_URL = "KUFANG_V2_BASE_URL"
ENV_TOKEN = "KUFANG_V2_TOKEN"
TOKEN = re.compile(r"[a-zA-Z0-9_-]{43}")
ERROR_CODE = re.compile(r"[A-Z][A-Z0-9_]{0,63}")
EVIDENCE_RETRY_MAX_SECONDS = 4


@dataclass(frozen=True)
class APIError(Exception):
    status: int
    code: str
    field: str | None = None
    retry_after: int | None = None


class TransportError(Exception):
    """The request may have reached the server."""


class BasisResponseTooLarge(TransportError):
    """The successful read-only basis response exceeded the client byte cap."""


class UnknownOutcome(Exception):
    """Commit status could not be established."""


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def credentials(path: Path | None) -> tuple[str, str]:
    config: dict[str, str] = {}
    if path is not None:
        for line in read_limited(path, 16 * 1024).decode("utf-8-sig").splitlines():
            line = line.strip()
            if not line or line.startswith("#"):
                continue
            key, separator, value = line.partition("=")
            if not separator or key not in (ENV_URL, ENV_TOKEN) or key in config:
                raise InputError("invalid intake config entry")
            value = value.strip()
            if value and value[0] in ('"', "'"):
                if len(value) < 2 or value[-1] != value[0]:
                    raise InputError("invalid quoted intake config value")
                value = value[1:-1]
            config[key] = value
    return config.get(ENV_URL, os.getenv(ENV_URL, "")), config.get(
        ENV_TOKEN, os.getenv(ENV_TOKEN, "")
    )


class IntakeClient:
    def __init__(self, base_url: str, token: str, timeout: float = 30.0) -> None:
        try:
            origin = urlsplit(base_url)
            valid_port = origin.port
        except ValueError as exc:
            raise InputError("invalid intake base URL") from exc
        if (
            origin.scheme not in ("https", "http")
            or not origin.hostname
            or origin.username
            or origin.password is not None
            or origin.path not in ("", "/")
            or origin.query
            or origin.fragment
            or valid_port == 0
            or re.search(r"[\s\\]", base_url)
        ):
            raise InputError("intake base URL must be an HTTP(S) origin")
        if origin.scheme == "http" and origin.hostname not in (
            "127.0.0.1",
            "::1",
            "localhost",
        ):
            raise InputError("intake credentials require HTTPS outside loopback")
        if not TOKEN.fullmatch(token):
            raise InputError(
                "intake token must be an unpadded 43-character bearer credential"
            )
        self.prefix = base_url.rstrip("/") + "/api/v1/intake"
        self._token = token
        self.timeout = timeout
        self._opener = build_opener(ProxyHandler({}), NoRedirect())

    def call(
        self,
        method: str,
        route: str,
        status: int,
        *,
        payload: bytes | None = None,
        headers: dict[str, str] | None = None,
    ) -> tuple[Object, bool]:
        for attempt in range(3):
            try:
                return self._send(
                    method, route, status, payload=payload, headers=headers
                )
            except APIError as exc:
                if attempt == 2:
                    raise
                if exc.status == 429 and exc.retry_after:
                    sleep(exc.retry_after)
                elif (method, route, exc.status, exc.code) == (
                    "POST",
                    "/evidence",
                    503,
                    "RETRYABLE",
                ):
                    delay = exc.retry_after
                    sleep(
                        min(delay, EVIDENCE_RETRY_MAX_SECONDS)
                        if delay is not None
                        else 0.5 * 2**attempt
                    )
                else:
                    raise
        raise AssertionError("throttle retry loop did not terminate")

    def _send(
        self,
        method: str,
        route: str,
        status: int,
        *,
        payload: bytes | None = None,
        headers: dict[str, str] | None = None,
    ) -> tuple[Object, bool]:
        request = Request(
            self.prefix + route,
            data=payload,
            method=method,
            headers={
                "Authorization": "Bearer " + self._token,
                "Accept": "application/json",
                **(headers or {}),
            },
        )
        try:
            with self._opener.open(request, timeout=self.timeout) as response:
                raw = response.read(MAX_BODY + 1)
                if (
                    response.status == status
                    and len(raw) > MAX_BODY
                    and route == "/basis"
                ):
                    raise BasisResponseTooLarge("basis response exceeds 16 MiB")
                success = response.status == status and len(raw) <= MAX_BODY
                replayed = (
                    response.headers.get("Idempotency-Replayed", "").lower() == "true"
                )
                if not success or self._token.encode() in raw:
                    raise TransportError("invalid intake response")
                try:
                    envelope = object_(parse(raw), "intake response")
                    return object_(
                        envelope.get("data"), "intake response data"
                    ), replayed
                except InputError as exc:
                    raise TransportError("invalid intake JSON response") from exc
        except HTTPError as error:
            with error:
                try:
                    raw = error.read(32 * 1024)
                    body = object_(parse(raw), "intake error response")
                    failure = object_(body.get("error"), "intake error")
                    cat, field = failure.get("code"), failure.get("field")
                    if (
                        not isinstance(cat, str)
                        or not ERROR_CODE.fullmatch(cat)
                        or self._token in cat
                    ):
                        cat = "HTTP_ERROR"
                    if (
                        not isinstance(field, str)
                        or not field.startswith("/")
                        or len(field) > 1024
                        or self._token in field
                    ):
                        field = None
                except (InputError, OSError, http.client.HTTPException):
                    cat, field = "HTTP_ERROR", None
            raw_retry = error.headers.get("Retry-After", "")
            retry = (
                int(raw_retry) if re.fullmatch(r"0|[1-9][0-9]?", raw_retry) else None
            )
            raise APIError(
                error.code,
                cat,
                field,
                retry if retry is not None and retry <= 60 else None,
            ) from None
        except (OSError, URLError, http.client.HTTPException) as exc:
            raise TransportError("intake transport failed or timed out") from exc

    def post(
        self, route: str, payload: Object, status: int = 200, key: str | None = None
    ) -> tuple[Object, bool]:
        data = canonical(payload)
        if len(data) > MAX_BODY:
            raise InputError("JSON request exceeds 16 MiB", "LIMIT")
        headers = {"Content-Type": "application/json"}
        if key is not None:
            headers["Idempotency-Key"] = key
        return self.call("POST", route, status, payload=data, headers=headers)

    def basis(self, selection: Object) -> Object:
        return self.post("/basis", selection)[0]

    def preview(self, plan: Object) -> Object:
        return self.post("/preview", plan)[0]

    def upload(self, data: bytes, declaration: Object) -> Object:
        headers = {
            "Content-Type": declaration["mediaType"],
            "X-Content-Sha256": declaration["digest"],
            "Idempotency-Key": str(uuid4()),
        }
        result, _ = self.call("POST", "/evidence", 201, payload=data, headers=headers)
        if (
            result.get("digest") != declaration["digest"]
            or result.get("bytes") != declaration["bytes"]
        ):
            raise TransportError("evidence response did not acknowledge exact bytes")
        return result

    def apply(self, request: Object) -> tuple[Object, bool]:
        return self.post("/apply", request["apply"], 201, request["idempotencyKey"])

    def status(self, plan_id: str, version: int) -> Object:
        ident(plan_id, "plan ID")
        integer(version, "plan version", 1)
        return self.call("GET", f"/plans/{plan_id}/versions/{version}", 200)[0]


def plan_bundle(bundle: Object) -> tuple[Object, str]:
    plan = object_(bundle.get("plan"), "plan bundle")
    ident(plan.get("planId"), "plan ID")
    integer(plan.get("version"), "plan version", 1)
    value = digest(bundle.get("reviewDigest"), "plan review digest")
    if (plan.get("schemaVersion"), plan.get("mode")) not in (
        (1, "commissioning"),
        (2, "transaction"),
    ) or review_digest(plan) != value:
        raise InputError(
            "plan bundle changed; make and review a fresh plan", "REVIEW_REQUIRED"
        )
    return normalize_review(plan), value


def accepted_result(
    data: Object, plan: Object, review: str, approval: Object | None = None
) -> Object:
    if (
        data.get("planId") != plan["planId"]
        or data.get("version") != plan["version"]
        or data.get("reviewDigest") != review
        or (
            approval is not None
            and any(
                object_(data.get("approval"), "accepted approval").get(key) != member
                for key, member in approval.items()
            )
        )
    ):
        raise InputError(
            "the committed result belongs to a different reviewed request",
            "ACCEPTED_VERSION_MISMATCH",
        )
    if plan["schemaVersion"] == 2:
        check_accepted_transaction(data, plan)
    return data


def preview_bundle(client: IntakeClient, bundle: Object) -> Object:
    plan, review = plan_bundle(bundle)
    data = client.preview(plan)
    if data.get("reviewDigest") != review or data.get("skips") != plan["skips"]:
        raise InputError(
            "server preview disagrees with the locally normalized plan",
            "REVIEW_REQUIRED",
        )
    if plan["schemaVersion"] == 2:
        operation_digests(plan, data)
    return {"data": data}


def make_request(
    bundle: Object, preview: Object, attestation: bytes, artifact: bytes | None = None
) -> Object:
    plan, review = plan_bundle(bundle)
    data = object_(preview.get("data"), "preview artifact")
    if data.get("reviewDigest") != review or data.get("skips") != plan["skips"]:
        raise InputError(
            "approval requires the preview for exactly this plan", "REVIEW_REQUIRED"
        )
    if plan["schemaVersion"] == 2:
        operation_digests(plan, data)
        if any(
            finding.get("severity") == "blocker"
            and finding.get("code") != "FILE_REQUIRED"
            for finding in records(data.get("findings"), "preview findings")
        ):
            raise InputError(
                "live preview contains blocking findings", "REVIEW_REQUIRED"
            )
    if artifact == b"":
        raise InputError("review artifact must contain bytes")
    supplied = object_(parse(attestation), "approval attestation")
    if supplied.get("reviewDigest") != review:
        raise InputError(
            "approval artifact refers to a different preview digest", "REVIEW_REQUIRED"
        )
    reference = string(supplied.get("reference"), "approval reference")
    approved_at = instant(supplied.get("approvedAt"))
    if datetime.fromisoformat(approved_at) > datetime.now(UTC):
        raise InputError("approval instant is in the future", "INVALID_TIME")
    approval = {
        "reviewDigest": review,
        "approvedAt": approved_at,
        "reference": reference,
        "artifactDigest": sha(attestation if artifact is None else artifact),
    }
    return {
        "idempotencyKey": str(uuid4()),
        "apply": {"plan": plan, "approval": approval},
    }


def validate_request(request: Object) -> tuple[Object, Object, str]:
    ident(request.get("idempotencyKey"), "saved apply idempotency key")
    apply = object_(request.get("apply"), "saved apply envelope")
    if set(apply) != {"plan", "approval"}:
        raise InputError("saved apply envelope has invalid fields")
    approval = object_(apply["approval"], "saved approval")
    if set(approval) != {"reviewDigest", "reference", "approvedAt", "artifactDigest"}:
        raise InputError("saved approval has invalid fields")
    plan, review = plan_bundle(
        {"plan": apply["plan"], "reviewDigest": approval["reviewDigest"]}
    )
    string(approval.get("reference"), "saved approval reference")
    digest(approval.get("artifactDigest"), "saved approval artifact digest")
    if instant(approval.get("approvedAt")) != approval["approvedAt"]:
        raise InputError("saved approval instant is not in canonical form")
    return plan, approval, review


def stage_evidence(client: IntakeClient, plan: Object, bundle: Object) -> None:
    files = object_(bundle.get("evidenceFiles"), "local evidence files")
    declarations = records(plan.get("evidence"), "plan evidence")
    if len(declarations) > 256:
        raise InputError("evidence limit exceeded", "LIMIT")
    for declaration in declarations:
        value = digest(declaration.get("digest"), "evidence digest")
        data = Blob.from_descriptor(files.get(value)).read()
        if len(data) != declaration.get("bytes") or sha(data) != value:
            raise InputError(
                "local evidence differs from the approved content", "MISSING_EVIDENCE"
            )
        client.upload(data, declaration)


def send_apply(
    client: IntakeClient,
    request: Object,
    *,
    recovery: bool = False,
    stage_bundle: Object | None = None,
) -> Object:
    plan, approval, review = validate_request(request)

    def check_status() -> Object | None:
        try:
            found = client.status(plan["planId"], plan["version"])
        except APIError as exc:
            if exc.status == 404 and exc.code == "NOT_FOUND":
                return None
            raise
        return {
            "data": accepted_result(found, plan, review, approval),
            "meta": {"replayed": None, "recoveredByStatus": True},
        }

    if stage_bundle is not None and plan_bundle(stage_bundle) != (plan, review):
        raise InputError(
            "evidence bundle differs from the saved apply request", "REVIEW_REQUIRED"
        )
    if recovery:
        if found := check_status():
            return found
    if stage_bundle is not None:
        stage_evidence(client, plan, stage_bundle)

    for attempt in range(2):
        try:
            data, replayed = client.apply(request)
        except APIError as exc:
            if exc.status < 500:
                if attempt == 0 or exc.status not in (401, 403, 404, 429):
                    raise
                # These transport/visibility denials do not resolve the earlier POST.
                try:
                    if found := check_status():
                        return found
                except (TransportError, APIError):
                    pass
                raise UnknownOutcome from exc
        except TransportError:
            pass
        else:
            return {
                "data": accepted_result(data, plan, review, approval),
                "meta": {"replayed": replayed, "recoveredByStatus": False},
            }
        try:
            if found := check_status():
                return found
        except (TransportError, APIError) as exc:
            raise UnknownOutcome from exc
        if attempt == 1:
            raise UnknownOutcome
    raise AssertionError("apply retry loop did not terminate")
