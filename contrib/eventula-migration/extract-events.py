#!/usr/bin/env python3
"""Zieht die zu migrierenden Events samt Ticketarten und Ort als NDJSON.

Je Event eine Zeile, die Ticketarten und der Ort haengen darin. Test- und Draft-Events
kommen nicht mit; welche das sind, steht in SKIP und ist eine Entscheidung,
keine Heuristik.

    python3 extract-events.py > work/events.ndjson
"""

from __future__ import annotations

import json
import os
import subprocess
import sys
from html.parser import HTMLParser
from pathlib import Path

CONTAINER = os.environ.get("EVENTULA_CONTAINER", "eventula-mig")
PASSWORD_FILE = os.environ["EVENTULA_MYSQL_PW_FILE"]

# Die sechs Events, die migriert werden. Nicht dabei: 1 (INTERNAL TESTING),
# 5 (Attendee-Muelltonne) und 8 (SX29 Testlan) — Werkzeuge des Altsystems,
# keine Veranstaltungen.
EVENTS = [2, 3, 4, 6, 7, 9]

# SX31 ist das laufende Event. Es kommt denselben Weg wie die Historie und
# wird danach von Hand richtiggestellt (Runbook, Schritt 2.4).
LIVE_EVENT = 9

# Die "10er Reihe" gab sechs Personen Einlass und zehn Plaetze (vier fuer
# Ausruestung) — Konventix bildet das noch nicht ab, und verkauft wurde sie nie
# (0 Tickets in allen vier Arten). Sie kommt deshalb nicht mit; hat eine davon
# doch ein Ticket, bricht der Auszug ab, statt es still zu verlieren.
# Entscheidung 30.09.2026.
SKIP_TYPES = {55, 56, 62, 67}

# "+1 Tisch" ist ein Zusatzplatz ("additional seat") fuer eine Person mit
# eigenem Ticket: derselbe Platz wie ein Personenplatz, dieselbe Kategorie,
# nur bleibt der Stuhl am zweiten Tisch leer — kein Einlass. Diese Arten kommen ohne
# Admission-Grant; den Platz-Grant setzt die Konsole, sobald es den Sitzplan
# gibt (Runbook 2.5). Entscheidung 30.09.2026.
EXTRA_SEAT_TYPES = {5, 15, 24, 37, 51, 68}

# Crew- und Freitickets haben in Eventula keine Ticketart und keinen Kauf
# (`staff`/`free` am Ticket). Konventix braucht eine Art als Ziel: je Event,
# das solche Tickets hat, eine "Crew" und/oder eine "Freiticket" zu 0 Euro,
# mit Einlass, ohne Bestellung (Verkaufsschritt). Widerrufene zaehlen nicht.
# Entscheidung 30.09.2026.
SYNTHETIC_TYPES = {"staff": "Crew", "free": "Freiticket"}

SYNTHETIC_QUERY = f"""
select event_id, if(staff = 1, 'staff', 'free'), count(*)
  from tickets
 where event_id in ({','.join(map(str, EVENTS))})
   and ticket_type_id is null and revoked = 0 and (staff = 1 or free = 1)
 group by 1, 2 order by 1, 2
"""

# Eventulas Venue-Slugs sind Reste der Vorlage (`venuenamehere-9`); der
# Konventix-Slug ist die oeffentliche Adresse des Orts und wird deshalb hier
# entschieden. Ein Ort ohne Eintrag bricht den Auszug ab.
VENUE_SLUGS = {1: "mensa-hochschule-stralsund"}

# Eventula speichert das Land als Freitext, Konventix als ISO-3166-Code.
COUNTRIES = {"Germany": "DE", "Deutschland": "DE"}

VENUE_QUERY = """
select id, display_name, coalesce(address_1,''), coalesce(address_2,''),
       coalesce(address_street,''), address_postcode, address_city, address_country
  from event_venues order by id
"""

EVENT_QUERY = f"""
select id, display_name, slug, start, end, capacity, coalesce(desc_short,''),
       coalesce(event_venue_id,'')
  from events where id in ({','.join(map(str, EVENTS))}) order by id
"""

TYPE_QUERY = f"""
select tt.id, tt.event_id, tt.name, format(tt.price, 2), tt.quantity,
       tt.seatable, coalesce(tt.sale_start,''), coalesce(tt.sale_end,''),
       coalesce(tt.no_tickets_per_user,0),
       (select count(*) from tickets t where t.ticket_type_id = tt.id)
  from ticket_types tt
 where tt.event_id in ({','.join(map(str, EVENTS))})
 order by tt.event_id, tt.id
"""


def mysql(sql: str) -> list[list[str]]:
    password = Path(PASSWORD_FILE).read_text().strip()
    out = subprocess.run(
        ["docker", "exec", "-i", CONTAINER, "mysql",
         "-uroot", f"-p{password}", "--default-character-set=utf8mb4",
         "-N", "--raw", "eventula"],
        input=sql, capture_output=True, text=True, check=True,
    ).stdout
    return [line.split("\t") for line in out.splitlines() if line]


class _PlainText(HTMLParser):
    BLOCKS = {"p", "div", "br", "h1", "h2", "h3", "h4", "h5", "h6", "li", "ul", "ol", "blockquote"}

    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.parts: list[str] = []

    def handle_starttag(self, tag: str, attrs: list) -> None:
        if tag in self.BLOCKS:
            self.parts.append("\n")

    def handle_endtag(self, tag: str) -> None:
        if tag in self.BLOCKS:
            self.parts.append("\n")

    def handle_data(self, data: str) -> None:
        self.parts.append(data)


def plain_text(html: str) -> str | None:
    """Eventulas Kurzbeschreibung ist HTML aus einem Editor; Konventix zeigt die
    Event-Beschreibung als reinen Text (Landing.vue, Textinterpolation). Ohne
    Wandlung stuenden `<p>` und `style="…"` sichtbar auf der Event-Seite.
    Bloecke werden Zeilen, Links ihr Linktext (sie zeigten auf die alte
    Eventula-Seite desselben Events), geschuetzte Leerzeichen normale."""
    parser = _PlainText()
    parser.feed(html)
    parser.close()
    text = "".join(parser.parts).replace("\u00a0", " ")
    lines = [" ".join(line.split()) for line in text.split("\n")]
    return "\n".join(line for line in lines if line) or None


def blank(value: str) -> str | None:
    return None if value in ("", "NULL", "0000-00-00 00:00:00") else value


def disambiguate(types: list[dict]) -> int:
    """Macht die Namen der Ticketarten eines Events eindeutig.

    Eventula laesst zwei Ticketarten desselben Events denselben Namen tragen:
    SX27 hat zweimal "Standard", einmal zu 35 und einmal zu 20 Euro, beide
    verkauft. Der Import erkennt eine vorhandene Ticketart an `event + name` —
    ohne diese Unterscheidung faende die zweite die erste und der Import
    verlaese sich still auf eine Ticketart zu wenig, mit falsch zugeordneten
    Tickets im Verkaufsschritt.

    Der erste Traeger des Namens behaelt ihn, jeder weitere bekommt seinen
    Preis angehaengt. Gibt zurueck, wie viele umbenannt wurden.
    """
    seen: set[str] = set()
    renamed = 0

    for entry in types:
        if entry["name"] not in seen:
            seen.add(entry["name"])
            continue

        entry["name"] = f"{entry['name']} ({entry['unit_amount_net']} EUR)"
        renamed += 1

        if entry["name"] in seen:
            raise SystemExit(f"Ticketart {entry['legacy_id']} bleibt auch mit Preis "
                             f"mehrdeutig: {entry['name']!r}")

        seen.add(entry["name"])

    return renamed


def venues() -> dict[str, dict]:
    """Eventula-Orte in Konventix-Form, nach Eventula-Id.

    Eventula hat vier Adressfelder; `address_street` ist die Postanschrift und
    wird Zeile 1, `address_1`/`address_2` (Gebaeude, Zusatz) werden Zeile 2.
    """
    result = {}

    for venue_id, name, line_a, line_b, street, postcode, city, country in mysql(VENUE_QUERY):
        if int(venue_id) not in VENUE_SLUGS:
            continue
        if country not in COUNTRIES:
            raise SystemExit(f"Venue {venue_id}: Land {country!r} hat keinen ISO-Code in COUNTRIES")

        extra = ", ".join(p for p in (line_a.strip(), line_b.strip()) if p and p != "NULL")
        result[venue_id] = {
            "legacy_id": int(venue_id),
            "name": name,
            "slug": VENUE_SLUGS[int(venue_id)],
            "address_line1": street.strip(),
            "address_line2": extra or None,
            "postal_code": postcode.strip(),
            "city": city.strip(),
            "country_code": COUNTRIES[country],
        }

    return result


def main() -> None:
    places = venues()
    types_by_event: dict[str, list[dict]] = {}
    skipped = 0
    synthetic = 0

    for (type_id, event_id, name, price, quantity, seatable,
         sale_start, sale_end, per_user, sold) in mysql(TYPE_QUERY):
        if int(type_id) in SKIP_TYPES:
            if int(sold):
                raise SystemExit(f"Ticketart {type_id} ({name!r}) steht in SKIP_TYPES, "
                                 f"hat aber {sold} Tickets")
            skipped += 1
            continue

        types_by_event.setdefault(event_id, []).append({
            "legacy_id": int(type_id),
            "name": name,
            # Einlass fuer eine Person, ausser beim Ausruestungsplatz.
            "admission": int(type_id) not in EXTRA_SEAT_TYPES,
            # Brutto == Netto: der Betreiber ist Kleinunternehmer nach
            # §19 UStG (Entscheidung 22.09.2026, ADR-0030), also traegt die
            # Rechnung keine Umsatzsteuerzeile und der Eventula-Preis geht
            # unveraendert als `unitAmountNet` durch.
            "unit_amount_net": price.replace(",", ""),
            # `quantity` 0 heisst in Eventula unbegrenzt, nicht ausverkauft.
            "quota": int(quantity) or None,
            "seatable": seatable == "1",
            "sales_start": blank(sale_start),
            "sales_end": blank(sale_end),
            "max_per_registration": int(per_user) or None,
            "sold": int(sold),
        })

    for event_id, kind, count in mysql(SYNTHETIC_QUERY):
        types_by_event.setdefault(event_id, []).append({
            # Keine Eventula-Id: der Verkaufsschritt findet die Art ueber
            # `<kind>:<event>` in map/events.tsv.
            "legacy_id": f"{kind}:{event_id}",
            "name": SYNTHETIC_TYPES[kind],
            "admission": True,
            "unit_amount_net": "0.00",
            "quota": None,
            "seatable": False,
            "sales_start": None,
            "sales_end": None,
            "max_per_registration": None,
            "sold": int(count),
        })
        synthetic += 1

    total_types = 0
    renamed = 0

    used_venues: set[str] = set()

    for event_id, name, slug, start, end, capacity, description, venue_id in mysql(EVENT_QUERY):
        types = types_by_event.get(event_id, [])

        if venue_id and venue_id not in places:
            raise SystemExit(f"Event {event_id}: Venue {venue_id} hat keinen Slug in VENUE_SLUGS")
        if venue_id:
            used_venues.add(venue_id)
        renamed += disambiguate(types)
        total_types += len(types)

        print(json.dumps({
            "legacy_id": int(event_id),
            "name": name,
            "slug": slug,
            "starts_at": start,
            "ends_at": end,
            "capacity": int(capacity),
            "description": plain_text(description),
            # SX31 laeuft noch, alles andere ist vorbei. `concluded` und nicht
            # `archived`: die Teilnehmer sollen ihre Historie weiter sehen.
            "state": "published" if int(event_id) == LIVE_EVENT else "concluded",
            "venue": places.get(venue_id),
            "types": types,
        }, ensure_ascii=False))

    print(f"{len(mysql(EVENT_QUERY))} Events, {total_types} Ticketarten, "
          f"{renamed} davon zur Unterscheidung umbenannt, {skipped} ausgelassen, "
          f"{synthetic} Crew/Freiticket angelegt, "
          f"{len(used_venues)} Ort(e)",
          file=sys.stderr)


if __name__ == "__main__":
    main()
