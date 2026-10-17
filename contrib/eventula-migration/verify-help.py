#!/usr/bin/env python3
"""Vergleicht die importierten Hilfeseiten (FAQ) mit der Quelle.

    python3 verify-help.py work/help.ndjson

Liest die Listen `brands/{brand}/faq/categories` und `.../entries` ueber die Token-API
(KONVENTIX_API_URL, KONVENTIX_API_TOKEN, KONVENTIX_BRAND) und prueft je Zeile der NDJSON:
Referenz, Slug (der nice_name unveraendert), Sichtbarkeit (Status der Kategorie), Kategorie
und, dass eine Antwort mit Bildern in der Quelle `media:` enthaelt.

Beendet sich mit 1, sobald etwas abweicht.
"""

from __future__ import annotations

import json
import sys

from api import Client


def main() -> int:
    source = [json.loads(line) for line in open(sys.argv[1], encoding="utf-8") if line.strip()]
    categories = [row for row in source if row.get("kind") == "category"]
    entries = [row for row in source if row.get("kind") != "category"]

    client = Client.from_env()
    base = f"brands/{client.brand}/faq"
    target_categories = {row.get("reference"): row for row in client.pages(f"{base}/categories")}
    target_entries = {row.get("reference"): row for row in client.pages(f"{base}/entries")}

    failures = 0

    def ok(label: str) -> None:
        print(f"  ok   {label}")

    def fail(label: str, why: str) -> None:
        nonlocal failures
        failures += 1
        print(f"FAIL {label}: {why}")

    for category in categories:
        reference = f"eventula:help-category:{category['legacy_id']}"
        label = f"category {category['slug']} ({reference})"
        found = target_categories.get(reference)
        if found is None:
            fail(label, "missing on the target")
        elif found.get("slug") != category["slug"]:
            fail(label, f"slug {found.get('slug')!r} instead of {category['slug']!r}")
        elif found.get("published") != (category["status"] == "PUBLISHED"):
            fail(label, f"published {found.get('published')!r} for status {category['status']}")
        else:
            ok(label)

    images = 0
    for entry in entries:
        reference = f"eventula:help-entry:{entry['legacy_id']}"
        label = f"entry {entry['nice_name']} ({reference})"
        found = target_entries.get(reference)
        problems = []
        if found is None:
            fail(label, "missing on the target")
            continue
        if found.get("slug") != entry["nice_name"]:
            problems.append(f"slug {found.get('slug')!r} instead of {entry['nice_name']!r}")
        if found.get("categoryReference") != f"eventula:help-category:{entry['category_id']}":
            problems.append(f"category {found.get('categoryReference')!r}")
        if found.get("published") != (entry["category_status"] == "PUBLISHED"):
            problems.append(f"published {found.get('published')!r} for category status {entry['category_status']}")
        if entry["images"]:
            images += len(entry["images"])
            if "media:" not in (found.get("answer") or ""):
                problems.append("the answer has no media: image although the source had one")
        if problems:
            fail(label, "; ".join(problems))
        else:
            ok(label)

    extra_categories = set(target_categories) - {f"eventula:help-category:{c['legacy_id']}" for c in categories}
    for reference in sorted(r for r in extra_categories if r and r.startswith("eventula:help-category:")):
        fail(reference, "category on the target but not in the extract")

    extra = set(target_entries) - {f"eventula:help-entry:{e['legacy_id']}" for e in entries}
    for reference in sorted(r for r in extra if r and r.startswith("eventula:help-entry:")):
        fail(reference, "on the target but not in the extract")

    print(f"{len(categories)} categories, {len(entries)} entries, {images} images; failures: {failures}")
    return 1 if failures else 0


if __name__ == "__main__":
    sys.exit(main())
