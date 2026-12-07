import json
import os
from collections import deque
from http.server import BaseHTTPRequestHandler, HTTPServer
from io import BytesIO
from threading import Thread
from urllib.error import HTTPError

import pytest
from conftest import basis, place, put, uid

from uploads_v2.cli import main
from uploads_v2.client import (
    APIError,
    IntakeClient,
    TransportError,
    UnknownOutcome,
    make_request,
    preview_bundle,
    send_apply,
)
from uploads_v2.model import InputError, canonical, review_digest, sha

TOKEN = "a" * 43


def make_bundle():
    plan = {
        "schemaVersion": 1,
        "planId": uid(1),
        "version": 2,
        "mode": "commissioning",
        "evidence": [],
        "skips": [],
    }
    return {"plan": plan, "reviewDigest": review_digest(plan), "evidenceFiles": {}}


def files(bundle):
    art = (
        json.dumps(
            {
                "reviewDigest": bundle["reviewDigest"],
                "reference": "Synthetic review #2",
                "approvedAt": "2026-11-12T14:00:00-05:00",
            }
        )
        + "\n"
    ).encode()
    preview = {
        "data": {
            "reviewDigest": bundle["reviewDigest"],
            "skips": bundle["plan"]["skips"],
        }
    }
    return preview, art


def accepted(request):
    plan, approval = request["apply"]["plan"], request["apply"]["approval"]
    return {
        "planId": plan["planId"],
        "version": plan["version"],
        "reviewDigest": approval["reviewDigest"],
        "approval": approval,
    }


class Fake:
    def __init__(self, statuses=(), applies=()):
        self.statuses = deque(statuses)
        self.applies = deque(applies)
        self.calls = []

    def apply(self, request):
        self.calls.append(("apply", canonical(request)))
        result = self.applies.popleft()
        if isinstance(result, Exception):
            raise result
        return result

    def status(self, plan_id, version):
        self.calls.append(("status", (plan_id, version)))
        result = self.statuses.popleft()
        if isinstance(result, Exception):
            raise result
        return result


def test_approval_hash_binds_exact_bytes_andpreview():
    bundle = make_bundle()
    preview, art = files(bundle)
    request = make_request(bundle, preview, art)
    assert request["apply"]["approval"] == {
        "reviewDigest": bundle["reviewDigest"],
        "approvedAt": "2026-11-12T19:00:00.000000Z",
        "reference": "Synthetic review #2",
        "artifactDigest": sha(art),
    }
    assert make_request(bundle, preview, art + b" ")["apply"]["approval"][
        "artifactDigest"
    ] != sha(art)
    with pytest.raises(InputError, match="different preview"):
        make_request(
            bundle, preview, art.replace(bundle["reviewDigest"].encode(), b"f" * 64)
        )
    preview["data"]["skips"] = [{"rowId": uid(10), "reason": "another plan"}]
    with pytest.raises(InputError, match="exactly this plan"):
        make_request(bundle, preview, art)


def test_stale_plan_does_not_send_or_recover():
    bundle = make_bundle()
    request = make_request(bundle, *files(bundle))
    client = Fake(applies=[APIError(409, "STALE_VERSION")])
    with pytest.raises(APIError, match="STALE_VERSION"):
        send_apply(client, request)
    assert len(client.calls) == 1
    request["apply"]["plan"]["version"] = 3
    with pytest.raises(InputError, match="changed"):
        send_apply(client, request)
    assert len(client.calls) == 1


def test_lost_response_resolves_via_status_with_no_second_post():
    bundle = make_bundle()
    request = make_request(bundle, *files(bundle))
    result = accepted(request)
    client = Fake([result], [TransportError()])
    response = send_apply(client, request)
    assert response == {
        "data": result,
        "meta": {"replayed": None, "recoveredByStatus": True},
    }
    assert [value[0] for value in client.calls] == ["apply", "status"]


def test_404_after_ambiguous_response_replays_exact_key_and_bytes():
    bundle = make_bundle()
    request = make_request(bundle, *files(bundle))
    client = Fake(
        [APIError(404, "NOT_FOUND")], [TransportError(), (accepted(request), True)]
    )
    response = send_apply(client, request)
    assert response["meta"] == {"replayed": True, "recoveredByStatus": False}
    assert client.calls[0] == client.calls[2]
    assert client.calls[1] == ("status", (uid(1), 2))


def test_retries_bounded_with_outcome_unknown():
    bundle = make_bundle()
    request = make_request(bundle, *files(bundle))
    client = Fake(
        [APIError(404, "NOT_FOUND")] * 2, [APIError(503, "RETRYABLE"), TransportError()]
    )
    with pytest.raises(UnknownOutcome):
        send_apply(client, request)
    assert [name for name, _ in client.calls] == ["apply", "status"] * 2


def test_recovery_checks_approval_before_claiming_outcome():
    bundle = make_bundle()
    request = make_request(bundle, *files(bundle))
    result = accepted(request)
    result["approval"] = {**result["approval"], "artifactDigest": "b" * 64}
    client = Fake([result])
    with pytest.raises(InputError, match="different reviewed request"):
        send_apply(client, request, recovery=True)
    assert client.calls == [("status", (uid(1), 2))]


def test_loopback_transport_headers_evidence_and_no_redirect():
    bundle = make_bundle()
    plan = bundle["plan"]
    request = make_request(bundle, *files(bundle))
    calls = []
    secret_bytes = TOKEN.encode()
    body = b"synthetic original"
    declaration = {"digest": sha(body), "mediaType": "image/png", "bytes": len(body)}

    class Server(BaseHTTPRequestHandler):
        def log_message(self, *args):
            pass

        def do_GET(self):
            calls.append((self.path, self.headers.get("Authorization")))
            self.send_response(302)
            self.send_header("Location", "/forbidden-redirect-target")
            self.end_headers()

        def do_POST(self):
            data = self.rfile.read(int(self.headers.get("Content-Length", 0)))
            calls.append(
                (self.path, self.headers.get("Authorization"), data, dict(self.headers))
            )
            replayed = False
            if self.path.endswith("/preview"):
                response, status = (
                    {"reviewDigest": bundle["reviewDigest"], "skips": []},
                    200,
                )
            elif self.path.endswith("/evidence"):
                response, status = (
                    {"digest": sha(data), "bytes": len(data), "uploadId": uid(4)},
                    201,
                )
            else:
                response, status, replayed = accepted(request), 201, True
            self.send_response(status)
            self.send_header("Content-Type", "application/json")
            if replayed:
                self.send_header("Idempotency-Replayed", "true")
            self.end_headers()
            self.wfile.write(canonical({"data": response}))

    port = int(os.getenv("KUFANG_UPLOADS_TEST_PORT", "8320"))
    with HTTPServer(("127.0.0.1", port), Server) as endpoint:
        worker = Thread(target=endpoint.serve_forever)
        worker.start()
        try:
            client = IntakeClient(f"http://127.0.0.1:{endpoint.server_port}", TOKEN)
            assert (
                preview_bundle(client, bundle)["data"]["reviewDigest"]
                == bundle["reviewDigest"]
            )
            assert client.upload(body, declaration)["digest"] == declaration["digest"]
            assert send_apply(client, request)["meta"]["replayed"]
            with pytest.raises(APIError) as error:
                client.status(uid(1), 2)
            assert error.value.status == 302
        finally:
            endpoint.shutdown()
            worker.join()
    assert len(calls) == 4
    assert all(call[1].encode() == b"Bearer " + secret_bytes for call in calls)
    assert calls[0][2] == canonical(plan)
    assert calls[1][3]["X-Content-Sha256"] == declaration["digest"]
    assert calls[1][3]["Content-Type"] == "image/png"
    assert calls[2][3]["Idempotency-Key"] == request["idempotencyKey"]
    assert calls[2][2] == canonical(request["apply"])


@pytest.mark.parametrize(
    "failures, waits, succeeded",
    [
        ([(503, "RETRYABLE", "1")], [1], True),
        ([(503, "RETRYABLE", "60"), (503, "RETRYABLE", "invalid")], [4, 1], True),
        ([(503, "RETRYABLE", None)] * 3, [0.5, 1], False),
        ([(503, "HTTP_ERROR", "1")], [], False),
        ([(502, "RETRYABLE", "1")], [], False),
        ([(415, "UNSUPPORTED_MEDIA", None)], [], False),
        ([(429, "THROTTLED", "12")], [12], True),
        ([(429, "THROTTLED", "0")], [], False),
    ],
)
def test_evidence_retry_is_bounded_and_reuses_exact_request(
    monkeypatch, failures, waits, succeeded
):
    body = b"synthetic original"
    declaration = {"digest": sha(body), "mediaType": "image/png", "bytes": len(body)}
    calls = []
    sleeps = []

    class Response(BytesIO):
        status = 201
        headers = {}

    def open_(request, **_):
        calls.append((request.data, request.headers))
        if len(calls) <= len(failures):
            status, code, retry = failures[len(calls) - 1]
            raw = (
                canonical({"error": {"code": code}})
                if code != "HTTP_ERROR"
                else b"invalid"
            )
            raise HTTPError(
                request.full_url, status, "", {"Retry-After": retry or ""}, BytesIO(raw)
            )
        return Response(canonical({"data": declaration}))

    client = IntakeClient("http://127.0.0.1", TOKEN)
    monkeypatch.setattr(client._opener, "open", open_)
    monkeypatch.setattr("uploads_v2.client.sleep", sleeps.append)
    if succeeded:
        assert client.upload(body, declaration) == declaration
    else:
        with pytest.raises(APIError) as exc:
            client.upload(body, declaration)
        assert (exc.value.status, exc.value.code) == failures[-1][:2]
    assert sleeps == waits
    assert len(calls) == len(waits) + 1
    assert calls[0][1]["X-content-sha256"] == declaration["digest"]
    assert calls[0][1]["Idempotency-key"]
    assert all(call == calls[0] for call in calls)


def test_non_evidence_requests_do_not_use_evidence_retry(monkeypatch):
    calls = []

    def open_(request, **_):
        calls.append(request.full_url)
        response = BytesIO(canonical({"error": {"code": "RETRYABLE"}}))
        raise HTTPError(request.full_url, 503, "", {"Retry-After": "1"}, response)

    client = IntakeClient("http://127.0.0.1", TOKEN)
    monkeypatch.setattr(client._opener, "open", open_)
    monkeypatch.setattr(
        "uploads_v2.client.sleep", lambda delay: pytest.fail(f"slept {delay}")
    )
    with pytest.raises(APIError, match="RETRYABLE"):
        client.preview(make_bundle()["plan"])
    assert len(calls) == 1


def test_cli_refuses_to_overwrite_recovery_request(monkeypatch, tmp_path, capsys):
    bundle = make_bundle()
    preview, artifact = files(bundle)
    config = tmp_path / "synthetic.env"
    config.write_text(
        f"KUFANG_V2_BASE_URL=http://127.0.0.1:8320\nKUFANG_V2_TOKEN='{TOKEN}'\n"
    )
    plan_file, preview_file, approval_file, request_file = (
        tmp_path / name
        for name in ("plan.json", "preview.json", "approval.json", "request.json")
    )
    put(plan_file, bundle)
    put(preview_file, preview)
    approval_file.write_bytes(artifact)

    def mock_apply(self, request):
        assert json.loads(request_file.read_bytes()) == request
        assert os.stat(request_file).st_mode & 0o777 == 0o600
        return accepted(request), False

    monkeypatch.setattr(IntakeClient, "apply", mock_apply)
    args = [
        "--config-file",
        str(config),
        "apply",
        "--plan-file",
        str(plan_file),
        "--preview-file",
        str(preview_file),
        "--approval-file",
        str(approval_file),
        "--request-out",
        str(request_file),
    ]
    assert main(args) == 0
    first = request_file.read_bytes()
    assert main(args) == 1
    assert request_file.read_bytes() == first
    output = capsys.readouterr()
    assert TOKEN not in output.out + output.err
    assert (
        json.loads(output.out.splitlines()[1])["error"]["code"] == "REQUEST_FILE_EXISTS"
    )


def test_cli_offline_plan_does_not_need_credentials(
    batch, tmp_path, monkeypatch, capsys
):
    batch.save()
    artifact = tmp_path / "basis.json"
    put(artifact, {"data": basis(catalog=[place(uid(2), "A", parent=uid(1))])})
    monkeypatch.delenv("KUFANG_V2_TOKEN", raising=False)
    monkeypatch.delenv("KUFANG_V2_BASE_URL", raising=False)
    assert (
        main(
            [
                "plan",
                "--batch",
                str(batch.root),
                "--register",
                str(batch.register),
                "--mapping",
                str(batch.mapping),
                "--version",
                "1",
                "--basis-file",
                str(artifact),
            ]
        )
        == 0
    )
    output = json.loads(capsys.readouterr().out)
    assert output["plan"]["rooms"] == []
    assert output["reviewDigest"] == review_digest(output["plan"])


def test_throttle_reuses_exact_evidence_bytes_and_key(monkeypatch):
    client = IntakeClient("http://127.0.0.1:8320", TOKEN)
    calls, pauses = [], []

    def send(method, route, status, **kwargs):
        calls.append((method, route, status, kwargs))
        if len(calls) == 1:
            raise APIError(429, "THROTTLED", retry_after=2)
        return {"digest": sha(b"a"), "bytes": 1}, False

    monkeypatch.setattr(client, "_send", send)
    monkeypatch.setattr("uploads_v2.client.sleep", pauses.append)
    result = client.upload(
        b"a", {"digest": sha(b"a"), "mediaType": "image/png", "bytes": 1}
    )
    assert result["bytes"] == 1
    assert pauses == [2]
    assert calls[0] == calls[1]


def test_rehearsal_attestation_hashes_the_exact_separate_preview_file(
    monkeypatch, tmp_path, capsys
):
    bundle = make_bundle()
    preview, _ = files(bundle)
    plan_file, preview_file, approval_file, request_file = (
        tmp_path / name
        for name in ("plan.json", "preview.json", "approval.json", "request.json")
    )
    put(plan_file, bundle)
    private_report = json.dumps(preview, indent=2).encode() + b"\r\n"
    preview_file.write_bytes(private_report)
    put(
        approval_file,
        {
            "reviewDigest": bundle["reviewDigest"],
            "approvedAt": "2026-11-12T14:00:00-05:00",
            "reference": "local rehearsal, root authorization D-064",
        },
    )
    monkeypatch.setenv("KUFANG_V2_BASE_URL", "http://127.0.0.1:8320")
    monkeypatch.setenv("KUFANG_V2_TOKEN", TOKEN)
    monkeypatch.setattr(
        IntakeClient, "apply", lambda self, request: (accepted(request), False)
    )
    assert (
        main(
            [
                "apply",
                "--plan-file",
                str(plan_file),
                "--preview-file",
                str(preview_file),
                "--approval-file",
                str(approval_file),
                "--artifact-file",
                str(preview_file),
                "--request-out",
                str(request_file),
            ]
        )
        == 0
    )
    response = json.loads(capsys.readouterr().out)
    assert response["data"]["approval"]["artifactDigest"] == sha(private_report)
    assert (
        response["data"]["approval"]["reference"]
        == "local rehearsal, root authorization D-064"
    )


def test_cli_replay_posts_saved_envelope_without_checking_status(
    monkeypatch, tmp_path, capsys
):
    bundle = make_bundle()
    request = make_request(bundle, *files(bundle))
    saved = tmp_path / "request.json"
    put(saved, request)
    monkeypatch.setenv("KUFANG_V2_BASE_URL", "http://127.0.0.1:8320")
    monkeypatch.setenv("KUFANG_V2_TOKEN", TOKEN)

    def apply(self, received):
        assert canonical(received) == canonical(request)
        return accepted(request), True

    def status(*_args):
        pytest.fail("an explicit replay must reach POST")

    monkeypatch.setattr(IntakeClient, "apply", apply)
    monkeypatch.setattr(IntakeClient, "status", status)
    assert main(["apply", "--request", str(saved), "--replay"]) == 0
    assert json.loads(capsys.readouterr().out)["meta"]["replayed"] is True
