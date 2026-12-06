"""Disposable Web Push provider fixture. Receives the encrypted wire request."""

import base64
import json
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlsplit

deliveries = []
statuses = {}
lock = threading.Lock()


class MockHandler(BaseHTTPRequestHandler):
    def log_message(self, *_):
        pass

    def respond(self, status, document=None):
        self.send_response(status)
        if document is not None:
            self.send_header("Content-Type", "application/json")
        self.end_headers()
        if document is not None:
            self.wfile.write(json.dumps(document).encode())

    def read_body(self):
        length = int(self.headers.get("Content-Length", "0"))
        if not 0 < length <= 8192:
            raise ValueError("Unexpected payload length")
        return self.rfile.read(length)

    def do_GET(self):
        if self.path != "/deliveries":
            return self.respond(404)
        with lock:
            snapshot = list(deliveries)
        return self.respond(200, snapshot)

    def do_DELETE(self):
        if self.path != "/deliveries":
            return self.respond(404)
        with lock:
            deliveries.clear()
            statuses.clear()
        return self.respond(204)

    def do_PUT(self):
        if self.path != "/status":
            return self.respond(404)
        try:
            settings = json.loads(self.read_body())
            path, status = settings["path"], settings["status"]
            if not path.startswith("/push/") or not 200 <= status <= 599:
                raise ValueError("Invalid mock response")
        except (AttributeError, KeyError, TypeError, ValueError):
            return self.respond(400)
        with lock:
            statuses[path] = status
        return self.respond(204)

    def do_POST(self):
        path = urlsplit(self.path).path
        if not path.startswith("/push/"):
            return self.respond(404)
        try:
            body = base64.b64encode(self.read_body()).decode()
        except ValueError:
            return self.respond(400)
        with lock:
            status = statuses.get(path, 201)
            deliveries.append({
                "path": path, "body": body, "status": status,
                "contentEncoding": self.headers.get("Content-Encoding"),
                "authorization": self.headers.get("Authorization"),
            })
        return self.respond(status)


if __name__ == "__main__":
    ThreadingHTTPServer(("0.0.0.0", 8081), MockHandler).serve_forever()
