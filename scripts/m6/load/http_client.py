"""Wire client shared by load and release. Only the scoped loopback listener is used."""
from dataclasses import dataclass
from http.client import HTTPConnection
import json
import time
from urllib.parse import urlencode, urlsplit

from fixture import ACTORS, instant

LOAD_ACTOR_HEADER = "X-Kufang-Load-Actor"


@dataclass
class Response:
    status: int
    headers: dict
    body: bytes
    started: float
    finished: float

    def data(self):
        return json.loads(self.body)["data"]

    def error(self):
        try:
            return json.loads(self.body)["error"]["code"]
        except (ValueError, KeyError, TypeError):
            return None


def check(response, status, code=None):
    observed = response.error() if status >= 400 else None
    if (response.status, observed) != (status, code):
        raise AssertionError(f"HTTP expected {status}/{code}, got {response.status}/{response.error()}")
    return response


class Session:
    def __init__(self, origin, login, password, *, load_ingress=False):
        endpoint = urlsplit(origin)
        port = endpoint.port
        if (port not in (*range(8310, 8320), *range(8340, 8350))
                or origin != f"http://127.0.0.1:{port}"):
            raise ValueError("S2 requires a scoped loopback listener")
        self.origin, self.port = origin, port
        self.headers = {"Origin": origin, "Accept": "application/json"}
        if load_ingress:
            if login not in ACTORS:
                raise ValueError("Unknown load ingress actor")
            self.headers[LOAD_ACTOR_HEADER] = login
        result = check(self.request("POST", "/session", {"login": "s2-" + login, "password": password}), 200)
        self.headers["Cookie"] = result.headers["set-cookie"].split(";", 1)[0]
        self.headers["X-CSRF-Token"] = result.data()["csrfToken"]

    def request(self, method, path, body=None, *, key=None, query=None, headers=None,
                timeout=30, on_response=None):
        params = "?" + urlencode(query) if query else ""
        request_headers = self.headers | {"X-P3A-Clock": instant(), "Connection": "close"}
        if key:
            request_headers["Idempotency-Key"] = key
        if body is not None and not isinstance(body, bytes):
            body = json.dumps(body, separators=(",", ":")).encode()
            request_headers["Content-Type"] = "application/json"
        if headers:
            request_headers.update(headers)
        connection = HTTPConnection("127.0.0.1", self.port, timeout=timeout)
        started = time.monotonic()
        try:
            connection.request(method, "/api/v1" + path + params, body, request_headers)
            if on_response:
                on_response(connection)
            response = connection.getresponse()
            payload = response.read()
            return Response(response.status, {k.lower(): v for k, v in response.getheaders()},
                            payload, started, time.monotonic())
        finally:
            connection.close()
