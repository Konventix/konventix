#!/usr/bin/env python3
"""Liest das Event-Setup (Kategorien, Sitzplan, Grants, Kontingente) einer Umgebung in eine Datei.

    KONVENTIX_SOURCE_API_URL=https://api.staging.example KONVENTIX_SOURCE_API_TOKEN=kvx_... \\
      python3 export-setup.py --out work/setup.json --events sx31 --plan sx31=<Plan-ULID>

Die Quelle ist nie das Ziel der Migration; deshalb eigene Variablen. Die
Ausgabe hat keine Kategorie-ULIDs (Spec §5.6).
"""

import argparse
import json
import os
import sys

from api import ApiError, Client
from setup_lib import SetupMismatch, export_setup


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--out", required=True)
    parser.add_argument("--events", default="sx31", help="Event-Slugs, kommagetrennt")
    parser.add_argument("--plan", action="append", default=[], help="EVENT=PLAN-ULID (es gibt keinen Listen-Endpunkt fuer Plaene)")
    parser.add_argument("--plan-name", default="Mensa")
    args = parser.parse_args()

    try:
        client = Client.from_env("KONVENTIX_SOURCE", brand=os.environ.get("KONVENTIX_SOURCE_BRAND", "sxlan"))
        plans = dict(p.split("=", 1) for p in args.plan)
        setup = export_setup(client, [e for e in args.events.split(",") if e], plans, args.plan_name)
    except (ApiError, SetupMismatch) as error:
        print(f"FEHLER {error}", file=sys.stderr)
        return 1

    with open(args.out, "w", encoding="utf-8") as handle:
        json.dump(setup, handle, ensure_ascii=False, indent=1, sort_keys=True)
        handle.write("\n")
    quotas = len(setup["quotas"])
    types = sum(len(e["types"]) for e in setup["events"].values())
    print(f"export: {len(setup['events'])} event(s), {types} type(s), {quotas} quota(s) -> {args.out}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
