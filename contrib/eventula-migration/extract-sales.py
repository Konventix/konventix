#!/usr/bin/env python3
"""Zieht die Eventula-Verkaeufe als NDJSON, bereits auf Konventix-ULIDs.

Je Zeile eine Gruppe: ein bezahlter Kauf mit seinen Tickets (wird eine
Bestellung) oder ein einzelnes Ticket ohne Bestellung (Crew, Freiticket,
`system`-Kauf). Die ULIDs kommen aus den Zuordnungen der Schritte 1 und 2:

    MAP_DIR=$WORK/map python3 extract-sales.py > work/sales.ndjson

Was nicht mitkommt, ist entschieden (30.09.2026), nicht geraten: widerrufene
Tickets, nicht bezahlte Abendkasse (`onsite` + `Pending`), Shop-Bestellungen,
Einlass-Historie.
"""

from __future__ import annotations

import json
import os
import subprocess
import sys
from collections import Counter
from pathlib import Path

CONTAINER = os.environ.get("EVENTULA_CONTAINER", "eventula-mig")
PASSWORD_FILE = os.environ["EVENTULA_MYSQL_PW_FILE"]
MAP_DIR = Path(os.environ.get("MAP_DIR", "map"))

# Dieselben sechs Events wie extract-events.py.
EVENTS = [2, 3, 4, 6, 7, 9]

# Eventulas Zahlungsart -> Konventix `payments.provider`. `system` sind die
# von der Orga ausgestellten Crew-Tickets aus SX30: keine Zahlung, keine
# Bestellung. Eine Art, die hier fehlt, bricht den Auszug ab.
PROVIDERS = {"PayPal Express": "paypal", "Stripe": "stripe", "onsite": "cash"}
NO_ORDER = {"system"}

TICKET_QUERY = f"""
select t.id, t.event_id, t.user_id, t.user_id,
       coalesce(t.ticket_type_id, ''), if(t.staff = 1, 'staff', if(t.free = 1, 'free', '')),
       t.created_at, coalesce(t.purchase_id, ''),
       coalesce(p.user_id, ''), coalesce(p.type, ''), coalesce(p.status, ''),
       coalesce(p.transaction_id, ''), coalesce(p.created_at, ''),
       coalesce(format(tt.price, 2), '0.00'), t.revoked
  from tickets t
  left join purchases p on p.id = t.purchase_id
  left join ticket_types tt on tt.id = t.ticket_type_id
 where t.event_id in ({','.join(map(str, EVENTS))})
 order by t.purchase_id, t.id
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


def load_maps() -> tuple[dict[str, str], dict[str, str], dict[str, str]]:
    """Eventula-Id -> ULID fuer Konten, Events und Ticketarten."""
    users = {}
    for line in (MAP_DIR / "users.tsv").read_text().splitlines():
        fields = line.split("\t")
        users[fields[0]] = fields[1]

    events, types = {}, {}
    for line in (MAP_DIR / "events.tsv").read_text().splitlines():
        fields = line.split("\t")
        if fields[0] == "event":
            events[fields[1]] = fields[2]
        elif fields[0] == "type":
            types[fields[1]] = fields[2]

    return users, events, types


def main() -> None:
    users, events, types = load_maps()
    skipped = Counter()
    orders: dict[str, dict] = {}
    singles: list[dict] = []
    per_event = Counter()

    for (ticket_id, event_id, user_id, holder_id, type_id, kind, ticket_at, purchase_id,
         buyer_id, purchase_type, purchase_status, transaction_id, purchased_at,
         price, revoked) in mysql(TICKET_QUERY):

        if revoked == "1":
            # 58 der 60 hatten ein gueltiges Ersatzticket im selben Event.
            skipped["widerrufen"] += 1
            continue
        if purchase_type == "onsite" and purchase_status == "Pending":
            skipped["Abendkasse unbezahlt"] += 1
            continue
        if purchase_id and purchase_status != "Success":
            raise SystemExit(f"Ticket {ticket_id}: Kauf {purchase_id} mit Status {purchase_status!r}")

        type_key = type_id or f"{kind}:{event_id}"
        if type_key not in types:
            raise SystemExit(f"Ticket {ticket_id}: Ticketart {type_key} fehlt in map/events.tsv")
        for legacy in (holder_id, buyer_id or user_id):
            if legacy not in users:
                raise SystemExit(f"Ticket {ticket_id}: Konto {legacy} fehlt in map/users.tsv")

        ticket = {
            "ticket_id": int(ticket_id),
            "event": events[event_id],
            # Die Anmeldung gehoert der Person, die teilgenommen hat, die
            # Bestellung der, die bezahlt hat (Entscheidung 30.09.2026). In
            # Eventula ist das `tickets.user_id` (zugewiesen) gegenueber
            # `owner_id` = `purchases.user_id` (Kaeufer) — belegt an den zwei
            # SX30-Tickets 503 und 535, wo sie auseinanderfallen.
            "holder": users[holder_id],
            "type": types[type_key],
            "type_key": type_key,
            # Eventula speichert keinen Kaufbetrag; der Preis der Art ist,
            # was bezahlt wurde. Crew/Freiticket: 0.
            "unit_amount": price.replace(",", "") if type_id else "0.00",
        }
        per_event[event_id] += 1

        if purchase_id and purchase_type not in NO_ORDER:
            if purchase_type not in PROVIDERS:
                raise SystemExit(f"Kauf {purchase_id}: Zahlungsart {purchase_type!r} ohne Zuordnung")
            order = orders.setdefault(purchase_id, {
                "kind": "order",
                "purchase_id": int(purchase_id),
                "buyer": users[buyer_id],
                "at": purchased_at,
                "provider": PROVIDERS[purchase_type],
                "transaction_id": transaction_id or None,
                "tickets": [],
            })
            order["tickets"].append(ticket)
        else:
            singles.append({
                "kind": "no_order",
                "purchase_id": int(purchase_id) if purchase_id else None,
                "at": ticket_at,
                "tickets": [ticket],
            })

    # Ohne Bestellung gibt es keinen Marker, an dem ein zweiter Lauf das
    # Ticket wiedererkennt; apply-sales.php zaehlt deshalb Anmeldungen je
    # (Person, Art, Zeitpunkt). `occurrence` sagt, die wievielte das ist.
    seen = Counter()
    for single in singles:
        ticket = single["tickets"][0]
        key = (ticket["holder"], ticket["type"], single["at"])
        seen[key] += 1
        single["occurrence"] = seen[key]

    for group in list(orders.values()) + singles:
        print(json.dumps(group, ensure_ascii=False))

    paid_tickets = sum(len(o["tickets"]) for o in orders.values())
    print(f"{len(orders)} Bestellungen mit {paid_tickets} Tickets, {len(singles)} Tickets ohne "
          f"Bestellung; ausgelassen: "
          + ", ".join(f"{n} {why}" for why, n in sorted(skipped.items())),
          file=sys.stderr)
    print("je Event: " + ", ".join(f"{e}={n}" for e, n in sorted(per_event.items(), key=lambda x: int(x[0]))),
          file=sys.stderr)


if __name__ == "__main__":
    main()
