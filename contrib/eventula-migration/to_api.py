#!/usr/bin/env python3
"""Macht aus den NDJSON-Auszuegen (extract-*.py) Nutzlasten fuer die Token-API.

Die Funktionen oben sind rein: Zeile rein, Nutzlast raus, kein Netz, keine
Dateien. Das Kommandozeilen-Ende unten liest und schreibt Dateien fuer
run-migration.sh:

    to_api.py accounts   work/users.ndjson            > payload/accounts.json
    to_api.py venue      work/events.ndjson           > payload/venue.json
    to_api.py events     work/events.ndjson           > payload/events.json
    to_api.py types      work/events.ndjson OUTDIR      (types-<legacy-id>.json je Event; stdout: "<id> <slug>")
    to_api.py sales      work/sales.ndjson MAPDIR OUTDIR (registrations.json, orders.json, buyers.json)
    to_api.py consents   POLICY GRANTED_AT buyers.json    > payload/consents-<policy>.json
    to_api.py policy-version TEXT.md VERSION REQUIRES(true|false) BASIS SLUG [SOURCE]
    to_api.py help       work/help.ndjson HELP_DIR OUTDIR (category-<id>.json, entry-<id>.json; stdout: "categories|entries<TAB>Pfad")

Zeiten: Eventula speichert UTC (Konten, Kaeufe, Tickets). Sie gehen als
`...Z` hinaus; der Server lehnt Zeiten ohne Zone und Zeiten in der Zukunft ab.
Ausnahme sind die Wanduhrzeiten der Events und Verkaufsfenster (ADR-0027): sie
gehen ohne Zone hinaus und werden in der Zeitzone des Events gelesen, genau
wie beim tinker-Lauf (apply-events.php).
"""

from __future__ import annotations

import base64
import json
import re
import sys
from decimal import Decimal
from pathlib import Path
from typing import Iterable, Iterator

BATCH_LIMIT = 500
EVENT_TIMEZONE = "Europe/Berlin"
BRAND_ADMIN_ROLE = "platform.brand-admin"

_MYSQL_TS = re.compile(r"^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})Z?$")


def utc(value: str | None) -> str | None:
    """`YYYY-MM-DD HH:MM:SS` (UTC, wie Eventula es speichert) -> `...Z`."""
    if value is None or value in ("", "NULL", "0000-00-00 00:00:00"):
        return None

    match = _MYSQL_TS.match(value)
    if match is None:
        raise ValueError(f"Zeitstempel {value!r} ist nicht YYYY-MM-DD HH:MM:SS")

    return f"{match.group(1)}T{match.group(2)}Z"


def chunks(items: list, size: int = BATCH_LIMIT) -> Iterator[list]:
    if size > BATCH_LIMIT:
        raise ValueError(f"Ein Batch hat hoechstens {BATCH_LIMIT} Eintraege")
    for start in range(0, len(items), size):
        yield items[start:start + size]


def account_payload(row: dict) -> dict:
    steam = None
    if row.get("steam_id"):
        steam = {
            "providerUserId": str(row["steam_id"]),
            "nickname": row.get("steam_nickname"),
            "avatarUrl": row.get("steam_avatar"),
        }

    return {
        "reference": f"user:{row['legacy_id']}",
        "username": row["username"],
        "name": row["name"],
        # Der Server senkt die Adresse; ein Steam-Konto ohne Adresse bekommt
        # dort den Platzhalter (#293).
        "email": row.get("email"),
        "passwordHash": row.get("password"),
        "createdAt": utc(row["created_at"]),
        "steam": steam,
        "roles": [BRAND_ADMIN_ROLE] if row.get("brand_admin") else [],
    }


def venue_payload(venue: dict) -> dict:
    return {
        "name": venue["name"],
        "slug": venue["slug"],
        "addressLine1": venue["address_line1"],
        "addressLine2": venue.get("address_line2"),
        "postalCode": venue["postal_code"],
        "city": venue["city"],
        "countryCode": venue["country_code"],
    }


def event_payload(event: dict) -> dict:
    # Wanduhrzeit in der Zeitzone des Events, ohne Zone (ADR-0027). Auch das
    # laufende Event kommt `unlisted` herein; oeffentlich macht es ein Mensch.
    return {
        "reference": f"event:{event['legacy_id']}",
        "slug": event["slug"],
        "name": event["name"],
        "description": event.get("description"),
        "startsAt": event["starts_at"],
        "endsAt": event["ends_at"],
        "timezone": EVENT_TIMEZONE,
        "state": event["state"],
        "visibility": "unlisted",
    }


def type_reference(legacy_id: int | str) -> str:
    return f"type:{legacy_id}"


def type_payload(entry: dict) -> dict:
    return {
        "reference": type_reference(entry["legacy_id"]),
        "name": entry["name"],
        # `external`: anderswo abgerechnet; keine Bestellung, keine Rechnungsnummer (#295).
        "settlement": "external",
        "visibility": "link",
        "approval": "none",
        "confirmationGate": "on_submit",
        "unitAmountNet": entry["unit_amount_net"],
        "taxClass": "standard",
        "salesStart": entry.get("sales_start"),
        "salesEnd": entry.get("sales_end"),
        "maxQuantityPerRegistration": entry.get("max_per_registration"),
        # "+1 Tisch" ist ein Zusatzplatz ohne Einlass: leere Liste.
        "grants": [{"kind": "admission", "role": "participant", "quantity": 1}] if entry["admission"] else [],
    }


def _lookup(table: dict, key: str, what: str) -> str:
    if key not in table:
        raise ValueError(f"{what} {key!r} fehlt in der Zuordnung")
    return table[key]


def registration_payload(group: dict, account_ref: dict, type_ref: dict) -> list[dict]:
    """Eine Anmeldung je Ticket, datiert auf den Kauf (Bestellung) bzw. das Ticket."""
    paid = group["kind"] == "order"

    return [
        {
            "reference": f"ticket:{ticket['ticket_id']}",
            "account": _lookup(account_ref, ticket["holder"], "Konto"),
            "registrationType": _lookup(type_ref, ticket["type_key"], "Ticketart"),
            "at": utc(group["at"]),
            "paymentStatus": "paid" if paid else "none",
        }
        for ticket in group["tickets"]
    ]


def order_payload(group: dict, account_ref: dict, labels: dict) -> dict:
    lines = [
        {
            "registration": f"ticket:{ticket['ticket_id']}",
            "label": _lookup(labels, ticket["type_key"], "Ticketart"),
            "unitAmountNet": ticket["unit_amount"],
            "taxClass": "standard",
        }
        for ticket in group["tickets"]
    ]
    total = sum((Decimal(ticket["unit_amount"]) for ticket in group["tickets"]), Decimal("0"))

    return {
        "reference": f"purchase:{group['purchase_id']}",
        "payer": _lookup(account_ref, group["buyer"], "Konto"),
        "at": utc(group["at"]),
        "provider": group["provider"],
        "transactionId": group.get("transaction_id"),
        # Brutto == Netto: Kleinunternehmer nach §19 UStG (ADR-0030).
        "expectedGross": f"{total:.2f}",
        "lines": lines,
    }


def buyer_references(groups: Iterable[dict], account_ref: dict) -> list[str]:
    """Die verschiedenen Zahler der Bestellungen, in Reihenfolge des ersten Kaufs."""
    seen: dict[str, None] = {}
    for group in groups:
        if group["kind"] == "order":
            seen.setdefault(_lookup(account_ref, group["buyer"], "Konto"), None)
    return list(seen)


def consent_item(policy: str, granted_at: str, accounts: list[str], version: str = "current") -> dict:
    return {"policy": policy, "version": version, "grantedAt": granted_at, "accounts": accounts}


def policy_version_payload(markdown: str, version: str, requires_consent: bool, lawful_basis: str,
                           slug: str, source: str = "eventula") -> dict:
    # `reference` macht den Entwurf wiederholbar: derselbe Text unter derselben
    # Referenz antwortet mit der vorhandenen Version statt einer zweiten.
    return {
        "version": version,
        "contentMarkdown": markdown,
        "requiresConsent": requires_consent,
        "lawfulBasis": lawful_basis,
        "reference": f"{source}:{slug}:{version}",
        "source": source,
    }


# --- Hilfeseiten (FAQ) ---------------------------------------------------------

_HELP_SLUG = re.compile(r"[a-z0-9]+(?:-[a-z0-9]+)*")


def help_category_payload(row: dict) -> dict:
    slug = row.get("slug") or ""
    if not _HELP_SLUG.fullmatch(slug):
        raise SystemExit(f"Hilfe-Kategorie {row.get('legacy_id')}: {slug!r} ist kein brauchbarer Slug; "
                         "der Server darf keinen erfinden, der alte Link muss unveraendert weiterleben")
    return {
        "reference": f"eventula:help-category:{row['legacy_id']}",
        "title": row["name"],
        "slug": slug,
        "description": row["description"] or None,
        "position": row["position"],
        "published": row["status"] == "PUBLISHED",
    }


def help_entry_payload(row: dict, markdown: str, images: list[dict]) -> dict:
    nice = row.get("nice_name") or ""
    if not _HELP_SLUG.fullmatch(nice) or len(nice) > 140:
        raise SystemExit(f"Hilfe-Eintrag {row.get('legacy_id')}: {nice!r} ist kein brauchbarer Slug; "
                         "der Server darf keinen erfinden, sonst bricht /help#<nice_name>")
    return {
        "reference": f"eventula:help-entry:{row['legacy_id']}",
        "categoryReference": f"eventula:help-category:{row['category_id']}",
        "question": row["display_name"],
        # Eventulas nice_name ist der Anker alter Links; extract-help.py prueft ihn, das hier ist das Netz darunter.
        "slug": nice,
        "answer": markdown.strip(),
        "visibility": "public",
        "position": row["position"],
        # Ein Eintrag hat in Eventula keinen eigenen Status: er ist so sichtbar wie seine Kategorie.
        "published": row["category_status"] == "PUBLISHED",
        "images": images,
    }


def _help_files(rows: list[dict], help_dir: Path, out: Path) -> list[tuple[str, Path]]:
    """Liest die durchgesehenen `<id>.md` und die Bilddateien; schreibt die Nutzlasten, liefert (Art, Pfad)."""
    out.mkdir(parents=True, exist_ok=True)
    written: list[tuple[str, Path]] = []
    for row in (r for r in rows if r.get("kind") == "category"):
        path = out / f"category-{row['legacy_id']}.json"
        path.write_text(json.dumps(help_category_payload(row), ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
        written.append(("categories", path))
    for row in (r for r in rows if r.get("kind") != "category"):
        markdown_file = help_dir / f"{row['legacy_id']}.md"
        if not markdown_file.is_file():
            raise SystemExit(f"{markdown_file} fehlt; zuerst --convert-help ausfuehren und das Ergebnis lesen")
        markdown = markdown_file.read_text(encoding="utf-8")
        images = []
        for image in row["images"]:
            image_file = help_dir / image["file"]
            if not image_file.is_file():
                raise SystemExit(f"Eintrag {row['legacy_id']}: Bild {image['name']} fehlt ({image_file})")
            images.append({"name": image["name"], "contentBase64": base64.b64encode(image_file.read_bytes()).decode(),
                           "alt": image["alt"]})
        listed = {image["name"] for image in images}
        for name in re.findall(r"\]\(image:([^)\s]+)\)", markdown):
            if name not in listed:
                raise SystemExit(f"{markdown_file}: Platzhalter image:{name} hat kein Bild "
                                 f"(vorhanden: {sorted(listed) or 'keins'}); bitte nicht umbenennen")
        path = out / f"entry-{row['legacy_id']}.json"
        path.write_text(json.dumps(help_entry_payload(row, markdown, images), ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
        written.append(("entries", path))
    return written


# --- Kommandozeile -----------------------------------------------------------

def _ndjson(path: str) -> list[dict]:
    return [json.loads(line) for line in Path(path).read_text(encoding="utf-8").splitlines() if line.strip()]


def _dump(value) -> None:
    json.dump(value, sys.stdout, ensure_ascii=False, indent=1)
    sys.stdout.write("\n")


def _read_maps(map_dir: Path) -> tuple[dict[str, str], dict[str, str]]:
    """ULID -> Konten-Referenz, Ticketart-Schluessel -> Name (aus map/*.tsv)."""
    accounts: dict[str, str] = {}
    for line in (map_dir / "users.tsv").read_text(encoding="utf-8").splitlines():
        fields = line.split("\t")
        accounts[fields[1]] = f"user:{fields[0]}"

    labels: dict[str, str] = {}
    for line in (map_dir / "events.tsv").read_text(encoding="utf-8").splitlines():
        fields = line.split("\t")
        if fields[0] == "type":
            labels[fields[1]] = fields[3]

    return accounts, labels


def main(argv: list[str]) -> int:
    command, args = argv[1], argv[2:]

    if command == "accounts":
        _dump([account_payload(row) for row in _ndjson(args[0])])
    elif command == "venue":
        venues = {e["venue"]["slug"]: e["venue"] for e in _ndjson(args[0]) if e["venue"]}
        if len(venues) != 1:
            raise SystemExit(f"Erwartet genau einen Ort, gefunden: {sorted(venues)}")
        _dump(venue_payload(next(iter(venues.values()))))
    elif command == "events":
        _dump([event_payload(row) for row in _ndjson(args[0])])
    elif command == "types":
        out = Path(args[1])
        out.mkdir(parents=True, exist_ok=True)
        for event in _ndjson(args[0]):
            (out / f"types-{event['legacy_id']}.json").write_text(
                json.dumps([type_payload(t) for t in event["types"]], ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
            print(f"{event['legacy_id']}\t{event['slug']}")
    elif command == "sales":
        groups = _ndjson(args[0])
        accounts, labels = _read_maps(Path(args[1]))
        type_ref = {key: type_reference(key) for key in labels}
        out = Path(args[2])
        out.mkdir(parents=True, exist_ok=True)

        registrations = [r for g in groups for r in registration_payload(g, accounts, type_ref)]
        orders = [order_payload(g, accounts, labels) for g in groups if g["kind"] == "order"]
        buyers = buyer_references(groups, accounts)
        for name, value in (("registrations", registrations), ("orders", orders), ("buyers", buyers)):
            (out / f"{name}.json").write_text(json.dumps(value, ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
        print(f"{len(registrations)} Anmeldungen, {len(orders)} Bestellungen, {len(buyers)} Kaeufer", file=sys.stderr)
    elif command == "consents":
        _dump([consent_item(args[0], args[1], json.loads(Path(args[2]).read_text(encoding="utf-8")))])
    elif command == "policy-version":
        markdown, version, requires, basis, slug = args[:5]
        _dump(policy_version_payload(Path(markdown).read_text(encoding="utf-8"), version, requires == "true", basis, slug,
                                     args[5] if len(args) > 5 else "eventula"))
    elif command == "help":
        for kind, path in _help_files(_ndjson(args[0]), Path(args[1]), Path(args[2])):
            print(f"{kind}\t{path}")
    else:
        raise SystemExit(f"Unbekanntes Kommando {command!r}")

    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
