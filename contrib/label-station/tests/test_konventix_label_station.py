"""Tests for the label station client against an in-process fake server.

`lp` and `lpstat` are shell shims on PATH; no CUPS needed. Run with
`python3 -m unittest discover -s contrib/label-station/tests`.
"""

import contextlib
import io
import json
import os
import stat
import sys
import tempfile
import threading
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))
import konventix_label_station as ls  # noqa: E402

TOKEN = "kls_testtoken"
PNG = b"\x89PNG\r\n\x1a\nfake"
SECRET_NAME = "Maximilian Mustermann"


class FakeState:
    def __init__(self):
        self.jobs = []
        self.expired = set()
        self.acked = []
        self.failed = []
        self.label_queries = []
        self.token = TOKEN


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def _send(self, status, body=b"", ctype="application/json"):
        self.send_response(status)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def _json(self, status, obj):
        self._send(status, json.dumps(obj).encode())

    def _auth(self):
        if self.headers.get("Authorization") != f"Bearer {self.server.state.token}":
            self._json(401, {"message": "Unauthenticated."})
            return False
        return True

    def station(self):
        return {"id": "S1", "label": "Einlass Nord",
                "event": {"id": "E1", "name": "SX31"}, "rotate": 90, "poll_seconds": 2}

    def do_GET(self):
        if not self._auth():
            return
        path, _, query = self.path.partition("?")
        st = self.server.state
        if path == "/api/label-station/ping":
            self._json(200, {"station": self.station()})
        elif path == "/api/label-station/jobs":
            jobs, st.jobs = st.jobs, []
            self._json(200, {"station": self.station(), "jobs": jobs})
        elif path.endswith("/label.png"):
            job_id = path.split("/")[-2]
            st.label_queries.append(query)
            if job_id in st.expired:
                self._json(410, {"message": "expired"})
            else:
                self._send(200, PNG, "image/png")
        else:
            self._json(404, {})

    def do_POST(self):
        if not self._auth():
            return
        length = int(self.headers.get("Content-Length") or 0)
        body = json.loads(self.rfile.read(length) or b"{}")
        st = self.server.state
        parts = self.path.split("/")
        if parts[-1] == "ack":
            st.acked.append(parts[-2])
        elif parts[-1] == "fail":
            st.failed.append((parts[-2], body.get("reason")))
        self._send(204)


def job(job_id, kind="first"):
    return {"id": job_id, "kind": kind, "created_at": "2026-11-04T10:00:00+00:00",
            "label_url": f"/api/label-station/jobs/{job_id}/label.png",
            "fields": {"username": "Frag0r", "name": SECRET_NAME, "seat": "G-12"}}


class StationTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        self.server.state = FakeState()
        self.state = self.server.state
        threading.Thread(target=self.server.serve_forever, daemon=True).start()
        self.addCleanup(self.server.server_close)
        self.addCleanup(self.server.shutdown)
        self.url = f"http://127.0.0.1:{self.server.server_address[1]}"
        self.bin = os.path.join(self.tmp.name, "bin")
        os.makedirs(self.bin)
        self.lp_log = os.path.join(self.tmp.name, "lp.log")
        self.shim("lp", f'echo "$@" >> {self.lp_log}\necho "request id is dymo-7 (1 file(s))"\n'
                  f'[ -f {self.tmp.name}/lp_fail ] && {{ echo "lp: boom" >&2; exit 1; }}\nexit 0')
        self.shim("lpstat", 'if [ "$1" = "-p" ]; then echo "printer dymo is idle.  enabled since now"; '
                  '[ "$2" = "missing" ] && exit 1; fi\nexit 0')
        old_path = os.environ["PATH"]
        os.environ["PATH"] = self.bin + os.pathsep + old_path
        self.addCleanup(os.environ.__setitem__, "PATH", old_path)

    def shim(self, name, body):
        path = os.path.join(self.bin, name)
        with open(path, "w") as f:
            f.write("#!/bin/sh\n" + body + "\n")
        os.chmod(path, os.stat(path).st_mode | stat.S_IXUSR)

    def station(self, **env):
        values = {"KONVENTIX_URL": self.url, "STATION_TOKEN": TOKEN, "PRINTER": "dymo",
                  "MEDIA": "w154h286.1", "WAIT_SECONDS": "0"}
        values.update(env)
        path = os.path.join(self.tmp.name, "env")
        with open(path, "w") as f:
            f.write("# comment\n" + "\n".join(f'{k}="{v}"' for k, v in values.items()))
        args = ls.build_parser().parse_args(["--config", path])
        sleeps = []
        st = ls.Station(ls.Config(ls.load_env(path), args), sleep=sleeps.append)
        st.sleeps = sleeps
        return st

    def lp_calls(self):
        if not os.path.exists(self.lp_log):
            return []
        return open(self.lp_log).read().splitlines()

    def test_check_ok(self):
        out = io.StringIO()
        with contextlib.redirect_stdout(out):
            code = self.station().check()
        text = out.getvalue()
        self.assertEqual(code, 0)
        self.assertIn("Einlass Nord", text)
        self.assertIn("SX31", text)
        self.assertIn("rotation 90", text)
        self.assertIn("queue", text)

    def test_check_missing_queue_fails(self):
        out = io.StringIO()
        with contextlib.redirect_stdout(out):
            code = self.station(PRINTER="missing").check()
        self.assertEqual(code, 1)
        self.assertIn("not found", out.getvalue())

    def test_one_cycle_prints_and_acks(self):
        self.state.jobs = [job("J1"), job("J2", "reprint")]
        self.assertEqual(self.station().once(), 0)
        self.assertEqual(self.state.acked, ["J1", "J2"])
        calls = self.lp_calls()
        self.assertEqual(len(calls), 2)
        self.assertIn("-d dymo -o media=w154h286.1 -t konventix-J1", calls[0])

    def test_lp_options_are_passed(self):
        self.state.jobs = [job("J1")]
        self.station(LP_OPTIONS="fit-to-page scaling=100").once()
        self.assertIn("-o fit-to-page -o scaling=100", self.lp_calls()[0])

    def test_print_failure_posts_fail(self):
        open(os.path.join(self.tmp.name, "lp_fail"), "w").close()
        self.state.jobs = [job("J1")]
        self.assertEqual(self.station().once(), 1)
        self.assertEqual(self.state.acked, [])
        self.assertEqual(self.state.failed[0][0], "J1")
        self.assertIn("lp exit 1", self.state.failed[0][1])

    def test_confirm_cups_completes(self):
        self.state.jobs = [job("J1")]
        self.assertEqual(self.station(CONFIRM_CUPS="1").once(), 0)
        self.assertEqual(self.state.acked, ["J1"])

    def test_confirm_cups_disabled_queue_fails(self):
        self.shim("lpstat", 'echo "printer dymo disabled since now - paused"')
        self.state.jobs = [job("J1")]
        self.assertEqual(self.station(CONFIRM_CUPS="1").once(), 1)
        self.assertEqual(self.state.failed[0][0], "J1")

    def test_401_on_once_and_loop_slow_retry(self):
        st = self.station(STATION_TOKEN="wrong")
        self.assertEqual(st.once(), 2)
        calls = []

        def stop():
            calls.append(1)
            return len(calls) > 2

        with self.assertLogs("label-station", "ERROR") as logs:
            st.run(should_stop=stop)
        self.assertIn("token revoked or wrong", logs.output[0])
        self.assertEqual(st.sleeps, [ls.AUTH_RETRY_SECONDS, ls.AUTH_RETRY_SECONDS])

    def test_410_skips_job_without_ack_or_fail(self):
        self.state.expired = {"J1"}
        self.state.jobs = [job("J1"), job("J2")]
        st = self.station()
        self.assertEqual(st.once(), 1)
        self.assertEqual(self.state.acked, ["J2"])
        self.assertEqual(self.state.failed, [])
        self.assertEqual(len(self.lp_calls()), 1)

    def test_dry_run_writes_png_and_json(self):
        out = os.path.join(self.tmp.name, "dry")
        self.state.jobs = [job("J1")]
        self.assertEqual(self.station(DRY_RUN_DIR=out).once(), 0)
        self.assertEqual(open(os.path.join(out, "J1.png"), "rb").read(), PNG)
        self.assertEqual(json.load(open(os.path.join(out, "J1.json")))["fields"]["seat"], "G-12")
        self.assertEqual(self.lp_calls(), [])
        self.assertEqual(self.state.acked, ["J1"])

    def test_rotate_parameter(self):
        self.state.jobs = [job("J1")]
        self.station(ROTATE="90").once()
        self.state.jobs = [job("J2")]
        self.station(ROTATE="0").once()
        self.state.jobs = [job("J3")]
        self.station().once()
        self.assertEqual(self.state.label_queries, ["rotate=90", "rotate=0", ""])

    def test_no_personal_data_in_logs(self):
        self.state.jobs = [job("J1")]
        with self.assertLogs("label-station", "INFO") as logs:
            self.station().once()
        joined = "\n".join(logs.output)
        self.assertIn("J1", joined)
        self.assertNotIn(SECRET_NAME, joined)
        self.assertNotIn("Frag0r", joined)

    def test_network_backoff_is_capped(self):
        st = self.station(KONVENTIX_URL="http://127.0.0.1:1")
        n = []

        def stop():
            n.append(1)
            return len(n) > 9

        st.run(should_stop=stop)
        self.assertEqual(st.sleeps[:6], [1, 2, 4, 8, 16, 30])
        self.assertEqual(max(st.sleeps), ls.MAX_BACKOFF)

    def test_print_file(self):
        f = os.path.join(self.tmp.name, "x.png")
        open(f, "wb").write(PNG)
        self.assertEqual(self.station().print_file(f), 0)
        self.assertIn("x.png", self.lp_calls()[0])


if __name__ == "__main__":
    unittest.main()
