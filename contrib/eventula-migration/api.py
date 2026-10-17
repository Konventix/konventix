#!/usr/bin/env python3
"""Kleiner HTTP-Client fuer die Konventix-Token-API (/v1), fuer run-migration.sh.

Der Token kommt aus KONVENTIX_API_TOKEN, die Basis-URL aus KONVENTIX_API_URL
(mit oder ohne `/v1`). Der Token steht nie in einer Ausgabe oder Fehlermeldung.
Klartext-HTTP gibt es nur nach loopback; alles andere muss https sein.

Harte Stopps, jeweils Exit 1 (Exit 4 bei HTTP 404, Exit 5 ohne endgueltige Antwort (keine Antwort, Timeout, HTTP 5xx), Exit 2 bei falscher Bedienung):
  * jede Antwort ausserhalb 2xx,
  * jeder Eintrag eines Batches mit Status `failed` (der naechste Batch wird nicht mehr gesendet),
  * eine Batch-Antwort mit anderer Laenge als die Anfrage,
  * ein Trockenlauf, den der Server nicht mit `Konventix-Dry-Run: true` bestaetigt,
  * ein Pruefwert (`check`), der nicht stimmt.

Kommandos (Pfade relativ zu /v1, `{brand}` wird durch KONVENTIX_BRAND ersetzt, Standard `sxlan`):

  api.py get   PATH [-q k=v ...] [--pick a.b[k=v].c] [--count] [--where k=v|k!=v|k~v|k^=prefix|k:empty ...]
                    [--find key=value]
  api.py post  PATH [--body JSON | --body-file F] [-q k=v ...] [--dry-run] [--idem KEY]
                    [--pick PATH] [--require-in PATH=TEXT]
  api.py put   PATH ...                      (wie post)
  api.py import PATH --items FILE --step NAME [--dry-run] [--epoch N]
  api.py check PATH [-q k=v ...] PFAD=SOLL ...
  api.py pick  FILE PATH                     (Wert aus einer gespeicherten JSON-Antwort)
"""

from __future__ import annotations

import argparse
import datetime
import email.utils
import hashlib
import http.client
import json
import os
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from typing import Any, Callable, Iterator

BATCH_LIMIT = 500  # what the API accepts per batch
# What the client sends per batch. An account costs the server about 140 ms (staging, 0.24.2), so
# 500 per request ran into PHP's 30-second limit; 100 stays well below it.
DEFAULT_BATCH_SIZE = 100
LOOPBACK = {"127.0.0.1", "localhost", "::1"}
SOURCE = "eventula"


def batch_size() -> int:
    """KONVENTIX_BATCH_SIZE, 1 bis BATCH_LIMIT; ohne Angabe DEFAULT_BATCH_SIZE."""
    raw = os.environ.get("KONVENTIX_BATCH_SIZE", "").strip()
    if not raw:
        return DEFAULT_BATCH_SIZE
    if not raw.isdigit() or not 1 <= int(raw) <= BATCH_LIMIT:
        raise ValueError(f"KONVENTIX_BATCH_SIZE must be a whole number from 1 to {BATCH_LIMIT}, got {raw!r}")
    return int(raw)


class ApiError(Exception):
    def __init__(self, message: str, status: int = 0, code: str = "", detail: str = "", replayed: bool = False):
        super().__init__(message)
        self.status = status
        self.code = code
        self.detail = detail
        self.replayed = replayed


class BatchFailed(Exception):
    def __init__(self, message: str, failures: list[dict] | None = None):
        super().__init__(message)
        self.failures = failures or []


def pick(document: Any, path: str) -> Any:
    """`a.b[name=x].c`: Schluessel, Listenauswahl nach Feld=Wert; fehlt etwas, kommt None."""
    current = document
    for part in re.findall(r"[^.\[\]]+(?:\[[^\]]+\])?", path):
        selector = None
        match = re.fullmatch(r"([^\[]+)\[([^\]]+)\]", part)
        if match:
            # `rows[a=1,b=2]`: every pair must match
            part, selector = match.group(1), [tuple(pair.split("=", 1)) for pair in match.group(2).split(",")]
        if not isinstance(current, dict) or part not in current:
            return None
        current = current[part]
        if selector:
            current = next((row for row in current if isinstance(row, dict)
                            and all(text(row.get(k)) == v for k, v in selector)), None)
            if current is None:
                return None
    return current


def text(value: Any) -> str:
    if isinstance(value, bool):
        return "true" if value else "false"
    if value is None:
        return ""
    return str(value)


def retry_after(value: str | None, default: float) -> float:
    """Retry-After is seconds or an HTTP date."""
    if not value:
        return default
    try:
        return max(0.0, float(value))
    except ValueError:
        pass
    try:
        when = email.utils.parsedate_to_datetime(value)
        return max(0.0, (when - datetime.datetime.now(when.tzinfo)).total_seconds())
    except (TypeError, ValueError):
        return default


def matches(row: dict, expression: str) -> bool:
    if expression.endswith(":empty"):
        return not row.get(expression[:-len(":empty")])
    for operator in ("^=", "!=", "~", "="):
        if operator in expression:
            key, want = expression.split(operator, 1)
            have = row.get(key)
            if operator == "^=":
                return text(have).startswith(want)
            if operator == "~":
                return isinstance(have, list) and want in [text(x) for x in have]
            return (text(have) == want) == (operator == "=")
    raise ValueError(f"Bedingung {expression!r} verstanden nicht")


class Client:
    def __init__(self, base_url: str, token: str, source: str = SOURCE, brand: str = "sxlan",
                 sleep: Callable[[float], None] = time.sleep, timeout: float = 120):
        parsed = urllib.parse.urlsplit(base_url)
        if parsed.scheme != "https" and parsed.hostname not in LOOPBACK:
            raise ValueError("Die API-URL muss https sein (Klartext-HTTP nur nach loopback)")
        base = base_url.rstrip("/")
        self.base = base if base.endswith("/v1") else base + "/v1"
        self._token = token
        self.source = source
        self.brand = brand
        self._sleep = sleep
        self._timeout = timeout

    @classmethod
    def from_env(cls, prefix: str = "KONVENTIX", **kwargs) -> "Client":
        url = os.environ.get(f"{prefix}_API_URL", "")
        token = os.environ.get(f"{prefix}_API_TOKEN", "")
        if not url:
            raise SystemExit(f"{prefix}_API_URL ist nicht gesetzt")
        if not token:
            raise SystemExit(f"{prefix}_API_TOKEN ist nicht gesetzt")
        kwargs.setdefault("brand", os.environ.get("KONVENTIX_BRAND", "sxlan"))
        return cls(url, token, **kwargs)

    # -- Anfragen ---------------------------------------------------------

    def url(self, path: str, query: dict | None = None) -> str:
        path = path.replace("{brand}", self.brand).lstrip("/")
        encoded = urllib.parse.urlencode({k: v for k, v in (query or {}).items() if v is not None})
        return f"{self.base}/{path}" + (f"?{encoded}" if encoded else "")

    def request(self, method: str, path: str, *, query: dict | None = None, body: Any = None,
                dry_run: bool = False, idem_key: str | None = None) -> tuple[int, dict, Any]:
        query = dict(query or {})
        if dry_run:
            query["dryRun"] = "true"
        headers = {"Authorization": f"Bearer {self._token}", "Accept": "application/json"}
        data = None
        if body is not None:
            data = json.dumps(body, ensure_ascii=False).encode("utf-8")
            headers["Content-Type"] = "application/json"
        if idem_key and not dry_run:
            headers["Idempotency-Key"] = idem_key

        for attempt in range(6):
            req = urllib.request.Request(self.url(path, query), data=data, headers=headers, method=method)
            try:
                with urllib.request.urlopen(req, timeout=self._timeout) as response:
                    status, response_headers, raw = response.status, dict(response.headers), response.read()
            except urllib.error.HTTPError as error:
                status, response_headers, raw = error.code, dict(error.headers), error.read()
            except urllib.error.URLError as error:
                raise ApiError(f"{method} {path}: keine Verbindung ({error.reason})") from None
            except (TimeoutError, OSError, http.client.HTTPException) as error:
                # Timeout / reset while sending or reading the answer: the call may or may not have taken effect.
                raise ApiError(f"{method} {path}: keine vollstaendige Antwort ({type(error).__name__})") from None

            lowered = {k.lower(): v for k, v in response_headers.items()}
            if status == 429 and attempt < 5:
                self._sleep(min(retry_after(lowered.get("retry-after"), 2 ** attempt), 120))
                continue
            break

        try:
            document = json.loads(raw) if raw else None
        except ValueError:
            document = {"detail": raw[:200].decode("utf-8", "replace")}

        replayed = lowered.get("idempotent-replayed") == "true"
        if not 200 <= status < 300:
            problem = document if isinstance(document, dict) else {}
            code = str(problem.get("code", ""))
            detail = str(problem.get("detail", "") or problem.get("title", ""))
            errors = problem.get("errors")
            if errors:
                detail += " " + json.dumps(errors, ensure_ascii=False)
            raise ApiError(f"{method} {path}: HTTP {status} {code}: {detail}".strip(), status, code, detail, replayed)

        if dry_run and lowered.get("konventix-dry-run") != "true":
            raise ApiError(f"{method} {path}: der Server hat den dry run nicht bestaetigt "
                           "(Konventix-Dry-Run fehlt) — Abbruch, es koennte echt geschrieben worden sein")

        lowered["_replayed"] = "true" if replayed else "false"
        return status, lowered, document

    def get(self, path: str, query: dict | None = None) -> Any:
        return self.request("GET", path, query=query)[2]

    def post(self, path: str, body: Any = None, **kwargs) -> Any:
        return self.request("POST", path, body=body if body is not None else {}, **kwargs)[2]

    def put(self, path: str, body: Any = None, **kwargs) -> Any:
        return self.request("PUT", path, body=body if body is not None else {}, **kwargs)[2]

    # -- Listen -----------------------------------------------------------

    def pages(self, path: str, query: dict | None = None) -> Iterator[dict]:
        query = {"limit": 200, **(query or {})}
        while True:
            document = self.get(path, query)
            yield from document["data"]
            next_link = (document.get("links") or {}).get("next")
            if not next_link:
                return
            cursor = urllib.parse.parse_qs(urllib.parse.urlsplit(next_link).query).get("cursor", [None])[0]
            if cursor is None:
                raise ApiError(f"GET {path}: links.next ohne cursor")
            query = {**query, "cursor": cursor}

    def find(self, path: str, key: str, value: str, query: dict | None = None) -> dict | None:
        return next((row for row in self.pages(path, query) if text(row.get(key)) == value), None)

    # -- Batches ----------------------------------------------------------

    def import_batches(self, path: str, items: list[dict], *, step: str, dry_run: bool = False,
                       epoch: int = 1, query: dict | None = None) -> dict:
        """Sendet `items` in Batches zu batch_size() Eintraegen; stoppt beim ersten Batch mit einem `failed`-Eintrag."""
        query = {"source": self.source, **(query or {})}
        totals = {"created": 0, "existing": 0, "failed": 0, "total": 0, "batches": 0, "replayed": 0}
        if not items:
            raise BatchFailed(f"{step}: no items to import (an empty payload is a mistake upstream, not a success)")

        size = batch_size()
        for index, start in enumerate(range(0, len(items), size)):
            batch = items[start:start + size]
            payload = {"items": batch}
            digest = hashlib.sha256(json.dumps(payload, sort_keys=True, ensure_ascii=False).encode()).hexdigest()[:16]
            key = f"{self.source}-e{epoch}-{step}-b{index}-{digest}"
            _, headers, document = self.request("POST", path, query=query, body=payload, dry_run=dry_run, idem_key=key)
            replayed = headers["_replayed"] == "true"
            results = (document or {}).get("data")

            if not isinstance(results, list) or len(results) != len(batch):
                got = len(results) if isinstance(results, list) else "no"
                raise BatchFailed(f"{step} batch {index}: the answer has {got} results for {len(batch)} items")

            if not all(isinstance(r, dict) for r in results):
                raise BatchFailed(f"{step} batch {index}: the answer holds an item that is not an object")
            unknown = [r for r in results if r.get("status") not in ("created", "existing", "failed")]
            if unknown:
                raise BatchFailed(f"{step} batch {index}: unexpected item status {unknown[0].get('status')!r} (item {unknown[0].get('index')})")
            failures = [{**r, "index": start + int(r["index"])} for r in results if r.get("status") == "failed"]
            if failures:
                lines = [f"  item {f['index']} ({f.get('reference')}): {f['problem']['status']} {f['problem']['code']}: {f['problem']['detail']}"
                         for f in failures[:20]]
                more = f"\n  ... and {len(failures) - 20} more" if len(failures) > 20 else ""
                hint = ("\n  (this answer was replayed from the Idempotency-Key cache; after fixing the cause on the server "
                        "rerun with KONVENTIX_IDEM_EPOCH set to a higher number)") if replayed else ""
                raise BatchFailed(f"{step} batch {index}: {len(failures)} of {len(batch)} items failed\n" + "\n".join(lines) + more + hint, failures)

            totals["batches"] += 1
            totals["total"] += len(batch)
            totals["replayed"] += int(replayed)
            for result in results:
                totals[result["status"]] += 1

        return totals


# -- Kommandozeile ---------------------------------------------------------

def _query(pairs: list[str]) -> dict:
    return dict(p.split("=", 1) for p in (pairs or []))


def _emit(value: Any) -> None:
    if isinstance(value, (dict, list)):
        print(json.dumps(value, ensure_ascii=False))
    else:
        print(text(value))


def _body(args) -> Any:
    if args.body_file:
        return json.load(sys.stdin if args.body_file == "-" else open(args.body_file, encoding="utf-8"))
    return json.loads(args.body) if args.body else {}


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(prog="api.py")
    sub = parser.add_subparsers(dest="command", required=True)

    getp = sub.add_parser("get")
    getp.add_argument("path")
    getp.add_argument("-q", action="append", default=[])
    getp.add_argument("--pick")
    getp.add_argument("--count", action="store_true")
    getp.add_argument("--where", action="append", default=[])
    getp.add_argument("--find")

    for name in ("post", "put"):
        writep = sub.add_parser(name)
        writep.add_argument("path")
        writep.add_argument("-q", action="append", default=[])
        writep.add_argument("--body")
        writep.add_argument("--body-file")
        writep.add_argument("--dry-run", action="store_true")
        writep.add_argument("--idem")
        writep.add_argument("--pick")
        writep.add_argument("--require-in", action="append", default=[])

    imp = sub.add_parser("import")
    imp.add_argument("path")
    imp.add_argument("--items", required=True)
    imp.add_argument("--step", required=True)
    imp.add_argument("--dry-run", action="store_true")
    imp.add_argument("--epoch", type=int, default=int(os.environ.get("KONVENTIX_IDEM_EPOCH", "1")))

    chk = sub.add_parser("check")
    chk.add_argument("path")
    chk.add_argument("-q", action="append", default=[])
    chk.add_argument("--baseline", help="JSON answer of the same path taken at run start; an expectation +N means baseline + N")
    chk.add_argument("expectations", nargs="+")

    pickp = sub.add_parser("pick")
    pickp.add_argument("file")
    pickp.add_argument("path")

    args = parser.parse_args(argv)

    if args.command == "pick":
        _emit(pick(json.load(open(args.file, encoding="utf-8")), args.path))
        return 0

    try:
        client = Client.from_env(source=os.environ.get("KONVENTIX_SOURCE", SOURCE))

        if args.command == "get":
            if args.count or args.find or args.where:
                rows = [r for r in client.pages(args.path, _query(args.q)) if all(matches(r, w) for w in args.where)]
                if args.count:
                    print(len(rows))
                elif args.find:
                    key, value = args.find.split("=", 1)
                    row = next((r for r in rows if text(r.get(key)) == value), None)
                    if row is not None:
                        _emit(pick(row, args.pick) if args.pick else row)
                else:
                    _emit(rows)
            else:
                document = client.get(args.path, _query(args.q))
                _emit(pick(document, args.pick) if args.pick else document)
        elif args.command in ("post", "put"):
            _, _, document = client.request(args.command.upper(), args.path, query=_query(args.q), body=_body(args),
                                            dry_run=args.dry_run, idem_key=args.idem)
            for requirement in args.require_in:
                where, needle = requirement.split("=", 1)
                haystack = text(pick(document, where))
                if needle not in haystack:
                    print(f"FEHLER {args.path}: {where} enthaelt nicht {needle!r}: {haystack!r}", file=sys.stderr)
                    return 5  # the server answered 2xx: the call may have taken effect, so this is not a refusal
            _emit(pick(document, args.pick) if args.pick else document)
        elif args.command == "import":
            items = json.load(open(args.items, encoding="utf-8"))
            totals = client.import_batches(args.path, items, step=args.step, dry_run=args.dry_run, epoch=args.epoch)
            print(f"{args.step}{' (dry run)' if args.dry_run else ''}: {totals['total']} items in {totals['batches']} batch(es), "
                  f"{totals['created']} created, {totals['existing']} existing, {totals['failed']} failed")
        elif args.command == "check":
            document = client.get(args.path, _query(args.q))
            failed = False
            baseline = json.load(open(args.baseline, encoding="utf-8")) if args.baseline else None
            for expectation in args.expectations:
                # The last "=" separates: a selector like quotas[name=X] holds one itself.
                where, _, want = expectation.rpartition("=")
                have = text(pick(document, where))
                if want.startswith("+"):
                    if baseline is None:
                        raise ValueError("an expectation +N needs --baseline")
                    base = pick(baseline, where) or 0
                    want = str(int(base) + int(want[1:]))
                    where = f"{where} (baseline {base})"
                ok = have == want
                failed |= not ok
                print(f"{'ok  ' if ok else 'FAIL'} {where}: {have!r}" + ("" if ok else f" (expected {want!r})"))
            return 1 if failed else 0
    except (ApiError, BatchFailed) as error:
        print(f"FEHLER {error}", file=sys.stderr)
        # 4 = HTTP 404: run-migration.sh unterscheidet "gibt es noch nicht" (im Trockenlauf erwartet) von echten Fehlern.
        if isinstance(error, ApiError) and (error.status == 0 or error.status >= 500):
            return 5  # no definite answer (no response, or a server-side 5xx): whether the call took effect is unknown
        return 4 if isinstance(error, ApiError) and error.status == 404 else 1
    except ValueError as error:
        print(f"FEHLER {error}", file=sys.stderr)
        return 2
    except Exception as error:  # noqa: BLE001 - never a traceback, never an exit code that reads as a refusal
        print(f"FEHLER unerwartet ({type(error).__name__}); ob der Aufruf wirkte, ist unbekannt", file=sys.stderr)
        return 5

    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
