"""Verify ingress limits and the network identities used by Kufang login."""

import http.client
import json
import os
import socket
import ssl
import time
from base64 import b64decode
from contextlib import ExitStack, closing
from hashlib import sha256
from uuid import uuid4

from p3a.db import connect
from p3a.p3b_delivery import image
from p3a.p3b_support import FIXTURE_PASSWORD, FIXTURE_PHC
from p3a.setup import principal, seed_principals
from p3a.wire import CLOCK


APP = int(os.environ["P3A_HTTP_PORT"])
EDGE = int(os.environ["KUFANG_PROXY_PORT"])
TLS_EDGE = int(os.environ["KUFANG_TLS_PROXY_PORT"])
ORIGIN = os.environ["BASE_URL"]
SPOOF = "203.0.113.91"
IMAGE_TYPE = "image/png"
SIZE = 16 * 1024 * 1024


def upload_socket(port, *, client=1, content_type=IMAGE_TYPE, length=128, forwarded=SPOOF):
    peer = socket.create_connection(("127.0.0.1", port), timeout=15)
    try:
        peer.sendall((
            "POST /api/v1/uploads HTTP/1.1\r\n"
            f"Host: 127.0.0.1:{port}\r\n"
            f"Content-Type: {content_type}\r\nContent-Length: {length}\r\n"
            f"X-Kufang-Fixture-Client: {client}\r\nX-Forwarded-For: {forwarded}\r\n"
            "Connection: close\r\n\r\n"
        ).encode())
    except BaseException:
        peer.close()
        raise
    return peer


def expect_upload(peer, status, code=None):
    with http.client.HTTPResponse(peer) as response:
        response.begin()
        payload = response.read()
        assert response.status == status, (status, response.status, payload)
        if code:
            assert json.loads(payload) == {"error": {"code": code, "field": None}}, payload
    print(f"PASS upload {status} {code or ''}".rstrip())


def upload_behind_edge(actor):
    payload = image(width=11, height=7)
    identity = principal(actor)
    digest = sha256(payload).hexdigest()
    with closing(http.client.HTTPConnection("127.0.0.1", EDGE, timeout=8)) as connection:
        connection.request("POST", "/api/v1/uploads", body=payload, headers={
            "Content-Type": IMAGE_TYPE, "Origin": ORIGIN, "X-P3A-Clock": CLOCK,
            "Cookie": f"kufang_session={identity.session}", "X-CSRF-Token": identity.csrf,
            "X-Kufang-Fixture-Client": "2", "X-Forwarded-For": SPOOF,
            "X-Content-Sha256": digest, "Idempotency-Key": str(uuid4()),
        })
        with connection.getresponse() as response:
            result = json.loads(response.read())
            assert response.status == 201, (response.status, result)
            data = result["data"]
            assert data["digest"] == digest and data["bytes"] == len(payload), data
    print("PASS second client behind the same trusted edge stages a synthetic image")


def check_slots(actor):
    # The held bodies occupy Nginx's access phase before PHP receives them.
    with closing(upload_socket(EDGE)) as first:
        time.sleep(0.15)
        upload_behind_edge(actor)
        with closing(upload_socket(EDGE, forwarded="203.0.113.92")) as spoof:
            expect_upload(spoof, 503, "RETRYABLE")
        first.sendall(b"x" * 128)
        expect_upload(first, 415, "UNSUPPORTED_MEDIA")

    with closing(upload_socket(APP)) as first:
        time.sleep(0.15)
        with closing(upload_socket(APP, client=2, forwarded="203.0.113.93")) as other:
            expect_upload(other, 503, "RETRYABLE")
        first.sendall(b"x" * 128)
        expect_upload(first, 415, "UNSUPPORTED_MEDIA")

    with ExitStack() as held:
        for client in range(1, 9):
            held.enter_context(closing(upload_socket(EDGE, client=client)))
        time.sleep(0.2)
        with closing(upload_socket(EDGE, client=9)) as ninth:
            expect_upload(ninth, 503, "RETRYABLE")


def check_precedence_and_deadline():
    for media, status, code in (("text/plain", 415, "UNSUPPORTED_MEDIA"), (IMAGE_TYPE, 413, "LIMIT")):
        with closing(upload_socket(APP, content_type=media, length=SIZE + 1)) as peer:
            expect_upload(peer, status, code)

    # Sending one byte below the five-second idle timeout still hits the
    # twelve-second wall-clock deadline and releases the admission slot.
    with closing(upload_socket(APP)) as slow:
        start = time.monotonic()
        for _ in range(3):
            time.sleep(3)
            slow.sendall(b"x")
        try:
            expect_upload(slow, 408)
        except http.client.RemoteDisconnected:
            print("PASS ingress closed a body that exceeded its wall-clock deadline")
        assert 11 <= time.monotonic() - start < 16
    with closing(upload_socket(APP, length=1)) as peer:
        peer.sendall(b"x")
        expect_upload(peer, 415, "UNSUPPORTED_MEDIA")


def failed_login(port, client):
    with closing(http.client.HTTPConnection("127.0.0.1", port, timeout=8)) as connection:
        connection.request("POST", "/api/v1/session", body=json.dumps({
            "login": f"synthetic-ingress-{port}-{client}",
            "password": "synthetic-invalid-ingress-fixture",
        }), headers={
            "Content-Type": "application/json", "Origin": ORIGIN, "X-P3A-Clock": CLOCK,
            "X-Kufang-Fixture-Client": str(client), "X-Forwarded-For": SPOOF,
            "X-Forwarded-Proto": "https", "Forwarded": f"for={SPOOF};proto=https",
        })
        with connection.getresponse() as response:
            result = json.loads(response.read())
            assert (response.status, result) == (401, {"error": {"code": "UNAUTHENTICATED", "field": None}})


def check_throttle_identity():
    with connect(os.environ["SEED_DSN"]) as seed:
        seed.execute("TRUNCATE kufang.auth_limit")
        try:
            for client in (1, 2):
                failed_login(EDGE, client)
            for client in (1, 2):
                failed_login(APP, client)
            networks = dict(seed.execute("""
                SELECT bucket, attempts FROM kufang.auth_limit WHERE bucket LIKE 'network:%'
            """))
            assert networks.pop("network:c00002", 0) == 1, networks
            assert networks.pop("network:c63364", 0) == 1, networks
            assert "network:cb0071" not in networks and list(networks.values()) == [2], networks
        finally:
            seed.execute("TRUNCATE kufang.auth_limit")
    print("PASS trusted and untrusted proxy connections share ingress and throttle identities")


def check_https_login(actor):
    with connect(os.environ["SEED_DSN"]) as seed:
        seed.execute("UPDATE kufang.account SET password_hash = %s WHERE id = %s", (FIXTURE_PHC, principal(actor).id))
    body = json.dumps({"login": f"synthetic-{actor}", "password": FIXTURE_PASSWORD})
    headers = {"Content-Type": "application/json", "X-P3A-Clock": CLOCK}
    # The disposable edge creates a fresh self-signed loopback certificate on startup.
    with closing(http.client.HTTPSConnection("127.0.0.1", TLS_EDGE, timeout=8,
                 context=ssl._create_unverified_context())) as connection:
        connection.request("POST", "/api/v1/session", body=body, headers=headers | {
            "Origin": f"https://127.0.0.1:{TLS_EDGE}", "X-Forwarded-Proto": "http",
        })
        with connection.getresponse() as response:
            result = json.loads(response.read())
            assert response.status == 200, (response.status, result)
            assert result["data"]["accountId"] == principal(actor).id, result
    print("PASS login through TLS termination with a trusted proxy")

    with closing(http.client.HTTPConnection("127.0.0.1", APP, timeout=8)) as connection:
        connection.request("POST", "/api/v1/session", body=body, headers=headers | {
            "Origin": ORIGIN, "X-Forwarded-Proto": "https", "X-Forwarded-For": SPOOF,
            "Forwarded": f"for={SPOOF};proto=https",
        })
        with connection.getresponse() as response:
            result = json.loads(response.read())
            assert response.status == 200, (response.status, result)
            assert result["data"]["accountId"] == principal(actor).id, result
    print("PASS direct HTTP login ignores spoofed forwarding headers")


def check_https_urls():
    origin = f"https://127.0.0.1:{TLS_EDGE}"
    path = f"/login?fixture={uuid4()}"
    with closing(http.client.HTTPSConnection("127.0.0.1", TLS_EDGE, timeout=8,
                 context=ssl._create_unverified_context())) as connection:
        connection.request("GET", path)
        with connection.getresponse() as response:
            markup = response.read()
            assert response.status == 200, response.status
            assert f'src="{origin}/build/assets/'.encode() in markup
    print("PASS TLS page generates asset URLs with the public origin and port")

    with connect(os.environ["SEED_DSN"]) as seed:
        sessions = [json.loads(b64decode(payload)) for (payload,) in seed.execute("SELECT payload FROM public.sessions")]
    assert any(session.get("_previous", {}).get("url") == origin + path for session in sessions)
    print("PASS the stored previous URL includes the public origin and port")



def get(path, *, with_headers=False):
    with closing(http.client.HTTPConnection("127.0.0.1", APP, timeout=8)) as connection:
        connection.request("GET", path)
        with connection.getresponse() as response:
            result = response.status, response.read()
            return (*result, response.getheader("Retry-After")) if with_headers else result


def check_public_ops_paths():
    for path in ("/api/v1/ops/status", "/index.php/api/v1/ops/status", "/INDEX.PHP/api/v1/ops/status",
                 "/index.php", "/index.php/ready"):
        status, body = get(path)
        # Laravel answers unknown API paths with JSON; nginx must refuse these first.
        assert status == 404 and b"<html>" in body and not body.lstrip().startswith(b"{"), (path, status, body)
    print("PASS the public listener refuses the ops route, including behind a script-name prefix")


def check_ready_budget():
    # Laravel serves /ready and /ready/ from the same route, so each spelling must be budgeted.
    for path in ("/ready", "/ready/"):
        time.sleep(6)
        results = [get(path, with_headers=True) for _ in range(40)]
        statuses = [status for status, _, _ in results]
        assert statuses[0] == 200 and 503 in statuses and set(statuses) <= {200, 503}, (path, statuses)
        for status, body, retry_after in results:
            expected = {"data": {"ready": True}} if status == 200 else {"error": {"code": "RETRYABLE", "field": None}}
            assert json.loads(body) == expected, (path, status, body)
            # Only nginx's budget refusal carries Retry-After: 1; an app readiness 503 does not.
            assert status == 200 or retry_after == "1", (path, status, retry_after)
        print(f"PASS external {path} probes share a bounded budget ({statuses.count(503)}/40 refused)")
    # Let the shared readiness budget refill for later probes.
    time.sleep(6)
    assert get("/ready")[0] == 200


if __name__ == "__main__":
    fixture_actor = f"ingress-fixture-{uuid4()}"
    with connect(os.environ["SEED_DSN"]) as fixture:
        seed_principals(fixture, (fixture_actor,))
    check_slots(fixture_actor)
    check_precedence_and_deadline()
    check_throttle_identity()
    check_https_login(fixture_actor)
    check_https_urls()
    check_public_ops_paths()
    check_ready_budget()
