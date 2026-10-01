"""A stub of the Konventix /v1 API on a loopback port, for the client and wrapper tests.

Routes are registered per (method, path); a handler gets the recorded request and
returns (status, body, headers). Nothing here ever talks to a real host.
"""

from __future__ import annotations

import json
import threading
from dataclasses import dataclass, field
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlsplit


@dataclass
class Recorded:
    method: str
    path: str
    query: dict
    headers: dict
    body: object


@dataclass
class StubApi:
    routes: dict = field(default_factory=dict)
    requests: list = field(default_factory=list)
    ack_dry_run: bool = True
    fallback: object = None  # callable(Recorded) -> (status, body[, headers]) | None, tried when no exact route matches
    server: ThreadingHTTPServer | None = None
    thread: threading.Thread | None = None

    def route(self, method: str, path: str, handler) -> None:
        """`handler` is (status, body[, headers]) or a callable(Recorded) returning that."""
        self.routes[(method, path)] = handler

    @property
    def url(self) -> str:
        return f"http://127.0.0.1:{self.server.server_address[1]}/v1"

    def calls(self, method: str, path: str) -> list[Recorded]:
        return [r for r in self.requests if r.method == method and r.path == path]

    def start(self) -> "StubApi":
        stub = self

        class Handler(BaseHTTPRequestHandler):
            def log_message(self, *args):  # keep pytest output pristine
                pass

            def _serve(self):
                parts = urlsplit(self.path)
                length = int(self.headers.get("Content-Length") or 0)
                raw = self.rfile.read(length) if length else b""
                body = json.loads(raw) if raw else None
                path = parts.path.removeprefix("/v1/")
                recorded = Recorded(self.command, path, {k: v[0] for k, v in parse_qs(parts.query).items()},
                                    {k.lower(): v for k, v in self.headers.items()}, body)
                stub.requests.append(recorded)
                handler = stub.routes.get((self.command, path))
                if handler is None and stub.fallback is not None:
                    handler = stub.fallback(recorded)
                    handler = None if handler is None else (lambda _r, answer=handler: answer)

                if handler is None:
                    status, payload, headers = 404, {"type": "about:blank", "title": "Not Found", "status": 404, "code": "not_found"}, {}
                else:
                    result = handler(recorded) if callable(handler) else handler
                    status, payload, headers = (result + ({},))[:3] if len(result) == 2 else result

                data = json.dumps(payload).encode()
                self.send_response(status)
                self.send_header("Content-Type", "application/problem+json" if status >= 400 else "application/json")
                self.send_header("Content-Length", str(len(data)))
                if stub.ack_dry_run and recorded.query.get("dryRun") == "true" and status < 400:
                    self.send_header("Konventix-Dry-Run", "true")
                for key, value in headers.items():
                    self.send_header(key, value)
                self.end_headers()
                self.wfile.write(data)

            do_GET = do_POST = do_PUT = do_DELETE = _serve

        self.server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        self.thread = threading.Thread(target=lambda: self.server.serve_forever(poll_interval=0.01), daemon=True)
        self.thread.start()
        return self

    def stop(self) -> None:
        self.server.shutdown()
        self.server.server_close()
        self.thread.join(timeout=5)
