#!/usr/bin/env python3
"""Konventix label station client (#655, AP6).

Pulls badge print jobs from Konventix, downloads each label as a PNG, prints it
through CUPS (`lp`) and reports the result back. Konventix never connects to the
station (NAT at the venue); the station polls. Standard library only, so a
fresh Raspberry Pi OS needs nothing but `cups`.

API contract: GET /api/label-station/{ping,jobs}, GET .../jobs/{id}/label.png,
POST .../jobs/{id}/ack and .../fail, with `Authorization: Bearer <token>`.

Data protection: a job's `fields` hold personal data. They are never logged
here; logs carry only the job id, the kind and the result. With --dry-run the
fields are written to the JSON file next to the PNG on purpose, so treat that
directory as personal data.
"""

from __future__ import annotations

import argparse
import json
import logging
import os
import re
import shutil
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

LOG = logging.getLogger("label-station")

DEFAULT_CONFIG = "/etc/konventix-label-station.env"
MAX_BACKOFF = 30.0
AUTH_RETRY_SECONDS = 60.0
FAIL_REASON_MAX = 200


class ApiError(Exception):
    """The server answered with an HTTP error status."""

    def __init__(self, status: int, message: str = ""):
        super().__init__(f"HTTP {status} {message}".strip())
        self.status = status


class NetError(Exception):
    """The server could not be reached (DNS, refused, timeout, TLS)."""


class PrintError(Exception):
    """Printing failed; the message is safe to send as the fail reason."""


def load_env(path: str) -> dict[str, str]:
    """Parse a systemd-style KEY=VALUE file. Missing file is an empty config."""
    values: dict[str, str] = {}
    try:
        handle = open(path, encoding="utf-8")
    except FileNotFoundError:
        return values
    with handle:
        for raw in handle:
            line = raw.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            key, _, value = line.partition("=")
            value = value.strip()
            if len(value) >= 2 and value[0] == value[-1] and value[0] in "\"'":
                value = value[1:-1]
            values[key.strip()] = value
    return values


class Config:
    def __init__(self, env: dict[str, str], args: argparse.Namespace):
        def pick(name: str, flag: str | None = None, default: str = "") -> str:
            cli = getattr(args, flag or name.lower(), None)
            if cli not in (None, ""):
                return str(cli)
            return env.get(name, os.environ.get(name, default))

        self.url = pick("KONVENTIX_URL").rstrip("/")
        self.token = pick("STATION_TOKEN", "token")
        self.printer = pick("PRINTER")
        self.media = pick("MEDIA")
        self.lp_options = pick("LP_OPTIONS")
        self.rotate = pick("ROTATE")
        self.poll_seconds = pick("POLL_SECONDS")
        self.wait_seconds = int(pick("WAIT_SECONDS", default="20") or 20)
        self.confirm_cups = pick("CONFIRM_CUPS", "confirm_cups", "0") in ("1", "true", "yes")
        self.confirm_timeout = float(pick("CONFIRM_TIMEOUT", default="90") or 90)
        self.dry_run_dir = pick("DRY_RUN_DIR", "dry_run")
        self.ack_in_dry_run = not getattr(args, "no_ack", False)
        if self.rotate not in ("", "0", "90"):
            raise SystemExit("ROTATE must be empty, 0 or 90")


class Station:
    def __init__(self, cfg: Config, sleep=time.sleep):
        self.cfg = cfg
        self.sleep = sleep

    # --- HTTP -------------------------------------------------------------

    def _request(self, method: str, path: str, body: dict | None = None,
                 timeout: float = 15.0) -> tuple[bytes, str]:
        url = path if path.startswith("http") else self.cfg.url + path
        data = json.dumps(body).encode() if body is not None else None
        req = urllib.request.Request(url, data=data, method=method)
        req.add_header("Authorization", f"Bearer {self.cfg.token}")
        req.add_header("Accept", "application/json, image/png")
        req.add_header("User-Agent", "konventix-label-station/1")
        if data is not None:
            req.add_header("Content-Type", "application/json")
        try:
            with urllib.request.urlopen(req, timeout=timeout) as resp:
                return resp.read(), resp.headers.get("Content-Type", "")
        except urllib.error.HTTPError as exc:
            raise ApiError(exc.code, exc.reason if isinstance(exc.reason, str) else "") from None
        except (urllib.error.URLError, OSError, TimeoutError) as exc:
            raise NetError(str(getattr(exc, "reason", exc))) from None

    def ping(self) -> dict:
        body, _ = self._request("GET", "/api/label-station/ping")
        return json.loads(body)["station"]

    def fetch_jobs(self) -> dict:
        wait = max(0, min(25, self.cfg.wait_seconds))
        body, _ = self._request("GET", f"/api/label-station/jobs?wait={wait}",
                                timeout=wait + 15)
        return json.loads(body)

    def download_label(self, job: dict) -> bytes:
        url = job["label_url"]
        if self.cfg.rotate != "":
            url += ("&" if "?" in url else "?") + "rotate=" + self.cfg.rotate
        body, _ = self._request("GET", url, timeout=30)
        return body

    def ack(self, job_id: str) -> None:
        self._request("POST", f"/api/label-station/jobs/{job_id}/ack", {})

    def fail(self, job_id: str, reason: str) -> None:
        self._request("POST", f"/api/label-station/jobs/{job_id}/fail",
                      {"reason": reason[:FAIL_REASON_MAX]})

    # --- printing ---------------------------------------------------------

    def lp_command(self, path: str, title: str) -> list[str]:
        cmd = ["lp", "-d", self.cfg.printer]
        if self.cfg.media:
            cmd += ["-o", f"media={self.cfg.media}"]
        if self.cfg.lp_options:
            for opt in self.cfg.lp_options.split():
                cmd += ["-o", opt]
        return cmd + ["-t", title, path]

    def print_png(self, png: bytes, title: str) -> None:
        if not self.cfg.printer:
            raise PrintError("no PRINTER configured")
        fd, path = tempfile.mkstemp(prefix="konventix-label-", suffix=".png")
        try:
            with os.fdopen(fd, "wb") as handle:
                handle.write(png)
            self._lp(path, title)
        finally:
            try:
                os.unlink(path)
            except OSError:
                pass

    def _lp(self, path: str, title: str) -> None:
        try:
            proc = subprocess.run(self.lp_command(path, title), capture_output=True,
                                  text=True, timeout=60)
        except FileNotFoundError:
            raise PrintError("lp not installed") from None
        except subprocess.TimeoutExpired:
            raise PrintError("lp timed out") from None
        if proc.returncode != 0:
            detail = (proc.stderr or proc.stdout).strip().replace("\n", " ")[:120]
            raise PrintError(f"lp exit {proc.returncode}: {detail}")
        if self.cfg.confirm_cups:
            match = re.search(r"request id is (\S+)", proc.stdout)
            if match:
                self._wait_for_cups(match.group(1))

    def _wait_for_cups(self, cups_job: str) -> None:
        """Wait until CUPS no longer lists the job; a disabled queue is a failure."""
        deadline = time.monotonic() + self.cfg.confirm_timeout
        while time.monotonic() < deadline:
            state = subprocess.run(["lpstat", "-p", self.cfg.printer],
                                   capture_output=True, text=True)
            if "disabled" in state.stdout or "stopped" in state.stdout.lower() \
                    or state.returncode != 0:
                raise PrintError("printer queue disabled or in error")
            queue = subprocess.run(["lpstat", "-o", self.cfg.printer],
                                   capture_output=True, text=True)
            if not re.search(rf"^{re.escape(cups_job)}\b", queue.stdout, re.M):
                return
            self.sleep(1)
        raise PrintError("CUPS job not completed in time")

    def print_file(self, path: str) -> int:
        try:
            self._lp(path, "konventix-test-file")
        except PrintError as exc:
            LOG.error("print-file failed: %s", exc)
            return 1
        LOG.info("print-file submitted to %s", self.cfg.printer)
        return 0

    # --- one job ----------------------------------------------------------

    def handle_job(self, job: dict) -> str:
        """Process one job. Returns printed | failed | skipped. Never raises."""
        job_id, kind = str(job.get("id", "?")), str(job.get("kind", "?"))
        try:
            result = self._handle_job(job, job_id, kind)
        except Exception as exc:  # the loop must survive anything
            LOG.error("job %s kind=%s result=error (%s)", job_id, kind, type(exc).__name__)
            result = "skipped"
        return result

    def _handle_job(self, job: dict, job_id: str, kind: str) -> str:
        try:
            png = self.download_label(job)
        except ApiError as exc:
            if exc.status in (404, 410):
                LOG.warning("job %s kind=%s result=skipped (label gone, HTTP %d)",
                            job_id, kind, exc.status)
            elif exc.status == 401:
                LOG.error("job %s kind=%s result=skipped (HTTP 401: token revoked or wrong)",
                          job_id, kind)
            else:
                LOG.error("job %s kind=%s result=skipped (label HTTP %d)", job_id, kind, exc.status)
            return "skipped"
        except NetError as exc:
            LOG.error("job %s kind=%s result=skipped (label download: %s)", job_id, kind, exc)
            return "skipped"

        if self.cfg.dry_run_dir:
            os.makedirs(self.cfg.dry_run_dir, exist_ok=True)
            with open(os.path.join(self.cfg.dry_run_dir, f"{job_id}.png"), "wb") as handle:
                handle.write(png)
            with open(os.path.join(self.cfg.dry_run_dir, f"{job_id}.json"), "w",
                      encoding="utf-8") as handle:
                json.dump(job, handle, indent=2, ensure_ascii=False)
            LOG.info("job %s kind=%s result=dry-run saved", job_id, kind)
            if not self.cfg.ack_in_dry_run:
                return "skipped"
        else:
            try:
                self.print_png(png, f"konventix-{job_id}")
            except PrintError as exc:
                LOG.error("job %s kind=%s result=failed (%s)", job_id, kind, exc)
                self._report(lambda: self.fail(job_id, str(exc)), job_id, "fail")
                return "failed"

        if self._report(lambda: self.ack(job_id), job_id, "ack"):
            LOG.info("job %s kind=%s result=printed", job_id, kind)
            return "printed"
        return "skipped"

    def _report(self, call, job_id: str, what: str) -> bool:
        delay = 1.0
        for attempt in range(4):
            try:
                call()
                return True
            except ApiError as exc:
                LOG.error("job %s %s rejected: HTTP %d", job_id, what, exc.status)
                return False
            except NetError as exc:
                LOG.warning("job %s %s network error (%s), retrying", job_id, what, exc)
                if attempt < 3:
                    self.sleep(delay)
                    delay = min(delay * 2, MAX_BACKOFF)
        LOG.error("job %s %s not delivered; the server will redeliver the job", job_id, what)
        return False

    # --- cycles -----------------------------------------------------------

    def cycle(self) -> tuple[list[str], int]:
        """One poll. Returns (results, poll_seconds). Raises ApiError/NetError."""
        data = self.fetch_jobs()
        server_poll = (data.get("station") or {}).get("poll_seconds")
        poll = float(self.cfg.poll_seconds or server_poll or 2)
        return [self.handle_job(job) for job in data.get("jobs", [])], poll

    def once(self) -> int:
        try:
            results, _ = self.cycle()
        except ApiError as exc:
            LOG.error("poll failed: HTTP %d%s", exc.status,
                      " (token revoked or wrong)" if exc.status == 401 else "")
            return 2
        except NetError as exc:
            LOG.error("poll failed: %s", exc)
            return 2
        LOG.info("cycle done: %d job(s)", len(results))
        return 1 if any(r != "printed" for r in results) else 0

    def run(self, should_stop=lambda: False) -> None:
        backoff = 1.0
        LOG.info("label station started, polling %s", self.cfg.url)
        while not should_stop():
            try:
                results, poll = self.cycle()
                backoff = 1.0
                if not results:
                    self.sleep(poll)
            except ApiError as exc:
                if exc.status == 401:
                    LOG.error("HTTP 401: token revoked or wrong; retrying in %ds",
                              AUTH_RETRY_SECONDS)
                    self.sleep(AUTH_RETRY_SECONDS)
                else:
                    LOG.error("poll failed: HTTP %d; retrying in %ds", exc.status, backoff)
                    self.sleep(backoff)
                    backoff = min(backoff * 2, MAX_BACKOFF)
            except NetError as exc:
                LOG.error("server unreachable (%s); retrying in %ds", exc, backoff)
                self.sleep(backoff)
                backoff = min(backoff * 2, MAX_BACKOFF)
            except (ValueError, KeyError) as exc:
                LOG.error("unexpected server answer (%s); retrying in %ds",
                          type(exc).__name__, backoff)
                self.sleep(backoff)
                backoff = min(backoff * 2, MAX_BACKOFF)

    # --- check ------------------------------------------------------------

    def check(self) -> int:
        problems = 0
        try:
            st = self.ping()
            event = (st.get("event") or {}).get("name", "?")
            print(f"OK   server: station '{st.get('label')}', event '{event}', "
                  f"server rotation {st.get('rotate')}, poll {st.get('poll_seconds')}s")
            if self.cfg.rotate != "":
                print(f"     local ROTATE={self.cfg.rotate} overrides the server rotation")
        except ApiError as exc:
            hint = " (token revoked or wrong)" if exc.status == 401 else ""
            print(f"FAIL server: HTTP {exc.status}{hint}")
            problems += 1
        except NetError as exc:
            print(f"FAIL server: unreachable: {exc}")
            problems += 1
        if shutil.which("lp"):
            print("OK   lp binary found")
        else:
            print("FAIL lp binary not found (apt install cups)")
            problems += 1
        if not self.cfg.printer:
            print("FAIL PRINTER is not set")
            problems += 1
        elif shutil.which("lpstat"):
            proc = subprocess.run(["lpstat", "-p", self.cfg.printer],
                                  capture_output=True, text=True)
            line = (proc.stdout or proc.stderr).strip().splitlines()
            if proc.returncode == 0:
                print(f"OK   queue: {line[0] if line else self.cfg.printer}")
                if "disabled" in proc.stdout:
                    print("WARN queue is disabled; run: sudo cupsenable " + self.cfg.printer)
            else:
                print(f"FAIL queue '{self.cfg.printer}' not found (lpstat -p)")
                problems += 1
        else:
            print("FAIL lpstat not found")
            problems += 1
        print("MEDIA: " + (self.cfg.media or "(not set; the queue default is used)"))
        return 1 if problems else 0


def build_parser() -> argparse.ArgumentParser:
    p = argparse.ArgumentParser(description="Konventix label station client")
    p.add_argument("--config", default=DEFAULT_CONFIG, help="env file (default %(default)s)")
    p.add_argument("--url", dest="konventix_url")
    p.add_argument("--token")
    p.add_argument("--printer")
    p.add_argument("--media")
    p.add_argument("--lp-options", dest="lp_options")
    p.add_argument("--rotate", choices=["0", "90"])
    p.add_argument("--poll-seconds", dest="poll_seconds")
    p.add_argument("--wait-seconds", dest="wait_seconds")
    p.add_argument("--confirm-cups", action="store_true", default=None, dest="confirm_cups")
    mode = p.add_mutually_exclusive_group()
    mode.add_argument("--check", action="store_true", help="check server, lp and queue")
    mode.add_argument("--once", action="store_true", help="one poll cycle, then exit")
    mode.add_argument("--print-file", metavar="FILE", help="print a local PNG and exit")
    p.add_argument("--dry-run", metavar="DIR", dest="dry_run",
                   help="save PNG + JSON into DIR instead of printing")
    p.add_argument("--no-ack", action="store_true", help="with --dry-run: do not ack the jobs")
    return p


def main(argv: list[str] | None = None) -> int:
    args = build_parser().parse_args(argv)
    logging.basicConfig(stream=sys.stdout, level=logging.INFO,
                        format="%(levelname)s %(message)s")
    cfg = Config(load_env(args.config), args)
    station = Station(cfg)
    if args.print_file:
        return station.print_file(args.print_file)
    if not cfg.url or not cfg.token:
        print("KONVENTIX_URL and STATION_TOKEN must be set (env file or flags)", file=sys.stderr)
        return 2
    if args.check:
        return station.check()
    if args.once:
        return station.once()
    try:
        station.run()
    except KeyboardInterrupt:
        pass
    return 0


if __name__ == "__main__":
    sys.exit(main())
