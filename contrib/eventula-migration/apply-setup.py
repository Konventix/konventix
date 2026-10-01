#!/usr/bin/env python3
"""Legt ein exportiertes Event-Setup in der Zielumgebung an und vergleicht danach.

    python3 apply-setup.py --setup work/setup.json --events-ndjson work/events.ndjson [--dry-run]

Ziel ist KONVENTIX_API_URL/KONVENTIX_API_TOKEN. Idempotent: Kategorien und
Kontingente werden nur angelegt, wenn es sie nicht gibt; Grants nur gesetzt,
wenn sie abweichen; ein Sitzplan nur, wenn die Zustandsdatei ihn nicht kennt.
Am Ende exportiert das Skript das Ziel noch einmal: 0 Abweichungen oder Exit 1.
Ein Sitzplan kommt als Entwurf; ihn zu veroeffentlichen bleibt Handarbeit.
"""

import argparse
import json
import sys
from pathlib import Path

from api import ApiError, Client
from setup_lib import SetupMismatch, apply_setup, read_ndjson


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--setup", required=True)
    parser.add_argument("--events-ndjson", required=True)
    parser.add_argument("--state", help="Zustandsdatei (Standard: <setup>.applied.json)")
    parser.add_argument("--dry-run", action="store_true")
    args = parser.parse_args()

    state = Path(args.state) if args.state else Path(args.setup + ".applied.json")
    try:
        setup = json.loads(Path(args.setup).read_text(encoding="utf-8"))
        apply_setup(Client.from_env(), setup, read_ndjson(args.events_ndjson), dry_run=args.dry_run, state_path=state)
    except (ApiError, SetupMismatch) as error:
        print(f"FEHLER {error}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
