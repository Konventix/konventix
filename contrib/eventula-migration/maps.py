#!/usr/bin/env python3
"""Schreibt map/users.tsv und map/events.tsv aus der API, im Format von extract-sales.py.

    maps.py OUTDIR work/events.ndjson

Beim tinker-Lauf kamen diese Zuordnungen aus den apply-Skripten; hier liest sie
das Skript aus den Referenzen, die die Imports gemerkt haben (`user:973`,
`type:55`). Fehlt ein Konto oder eine Ticketart aus dem Auszug, bricht es ab:
dann war ein Schritt davor nicht vollstaendig.
"""

from __future__ import annotations

import json
import sys
from pathlib import Path

from api import ApiError, Client


def build_maps(client: Client, events: list[dict]) -> tuple[list[str], list[str]]:
    brand = client.brand
    users = []
    for row in client.pages(f"brands/{brand}/imports/accounts", {"source": client.source}):
        reference = row.get("reference") or ""
        if reference.startswith("user:"):
            users.append(f"{reference.removeprefix('user:')}\t{row['id']}\t{row['username']}\texisting")

    event_ids = {row["slug"]: row["id"] for row in client.pages(f"brands/{brand}/events")}
    lines, missing = [], []
    for event in events:
        if event["slug"] not in event_ids:
            raise ApiError(f"Event {event['slug']} fehlt im Ziel")
        eid = event_ids[event["slug"]]
        lines.append(f"event\t{event['legacy_id']}\t{eid}\t{event['slug']}")
        by_reference = {t["reference"]: t for t in client.pages(f"brands/{brand}/events/{eid}/registration-types") if t.get("reference")}
        for wanted in event["types"]:
            row = by_reference.get(f"type:{wanted['legacy_id']}")
            if row is None:
                missing.append(f"{event['slug']}/{wanted['name']}")
            else:
                lines.append(f"type\t{wanted['legacy_id']}\t{row['id']}\t{wanted['name']}")
    if missing:
        raise ApiError("Ticketarten fehlen im Ziel: " + ", ".join(missing))

    return users, lines


def main(argv: list[str]) -> int:
    out = Path(argv[0])
    events = [json.loads(line) for line in Path(argv[1]).read_text(encoding="utf-8").splitlines() if line.strip()]
    try:
        users, lines = build_maps(Client.from_env(), events)
    except ApiError as error:
        print(f"FEHLER {error}", file=sys.stderr)
        return 1
    out.mkdir(parents=True, exist_ok=True)
    (out / "users.tsv").write_text("\n".join(users) + "\n", encoding="utf-8")
    (out / "events.tsv").write_text("\n".join(lines) + "\n", encoding="utf-8")
    print(f"maps: {len(users)} accounts, {sum(1 for l in lines if l.startswith('type'))} types", file=sys.stderr)
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
