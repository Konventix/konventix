#!/usr/bin/env python3
"""Vergleicht die importierten Verkaeufe mit dem Auszug.

    python3 verify-sales.py work/sales.ndjson map/sales.tsv kx-registrations.tsv kx-orders.tsv

`map/sales.tsv`:         ticket, eventula-id, Anmeldung, Bestellung|-, created|existing
`kx-registrations.tsv`:  id, registration_type_id, registrant_user_id, status, payment_status
`kx-orders.tsv`:         legacy_reference, id, payer_user_id, status, total_gross, provider, Zahl der Zahlungen

Beendet sich mit 1, sobald etwas abweicht.
"""

from __future__ import annotations

import json
import sys
from decimal import Decimal


def rows(path: str, width: int) -> list[list[str]]:
    result = []
    for line in open(path, encoding="utf-8"):
        fields = line.rstrip("\n").split("\t")
        if len(fields) == width:
            result.append(fields)
    return result


def main() -> int:
    source_path, map_path, registrations_path, orders_path = sys.argv[1:5]

    groups = [json.loads(line) for line in open(source_path, encoding="utf-8")]
    mapping = {int(f[1]): f for f in rows(map_path, 5) if f[0] == "ticket"}
    registrations = {f[0]: f for f in rows(registrations_path, 5)}
    orders = {f[0]: f for f in rows(orders_path, 7)}

    problems: list[str] = []
    tickets = 0
    expected_orders = 0

    for group in groups:
        paid = group["kind"] == "order"

        for ticket in group["tickets"]:
            tickets += 1
            mapped = mapping.get(ticket["ticket_id"])
            if mapped is None:
                problems.append(f"Ticket {ticket['ticket_id']}: keine Zeile in map/sales.tsv")
                continue

            found = registrations.get(mapped[2])
            if found is None:
                problems.append(f"Ticket {ticket['ticket_id']}: Anmeldung {mapped[2]} fehlt")
                continue
            if found[1] != ticket["type"]:
                problems.append(f"Ticket {ticket['ticket_id']}: Art {found[1]} statt {ticket['type']}")
            if found[2] != ticket["holder"]:
                problems.append(f"Ticket {ticket['ticket_id']}: Person {found[2]} statt {ticket['holder']}")
            if found[3] != "confirmed":
                problems.append(f"Ticket {ticket['ticket_id']}: Status {found[3]!r}")
            if found[4] != ("paid" if paid else "none"):
                problems.append(f"Ticket {ticket['ticket_id']}: Zahlstatus {found[4]!r}")
            if (mapped[3] == "-") == paid:
                problems.append(f"Ticket {ticket['ticket_id']}: Bestellung {mapped[3]!r} passt nicht zu {group['kind']}")

        if not paid:
            continue

        expected_orders += 1
        reference = f"purchase:{group['purchase_id']}"
        order = orders.get(reference)
        if order is None:
            problems.append(f"{reference}: Bestellung fehlt")
            continue

        total = sum(Decimal(t["unit_amount"]) for t in group["tickets"])
        if order[2] != group["buyer"]:
            problems.append(f"{reference}: Zahler {order[2]} statt {group['buyer']}")
        if order[3] != "paid":
            problems.append(f"{reference}: Status {order[3]!r}")
        if Decimal(order[4]) != total:
            # Waere das anders, stuende der §19-Schalter falsch (Runbook 2.1).
            problems.append(f"{reference}: brutto {order[4]} statt {total}")
        if order[5] != group["provider"]:
            problems.append(f"{reference}: Anbieter {order[5]!r} statt {group['provider']!r}")
        if order[6] != "1":
            problems.append(f"{reference}: {order[6]} Zahlungen statt genau einer")

    extra = set(orders) - {f"purchase:{g['purchase_id']}" for g in groups if g["kind"] == "order"}
    for reference in sorted(extra):
        problems.append(f"{reference}: in Konventix, aber nicht im Auszug")

    print(f"verglichen: {tickets} Tickets, {expected_orders} Bestellungen, Abweichungen: {len(problems)}")
    for problem in problems[:20]:
        print(f"  {problem}")
    if len(problems) > 20:
        print(f"  ... und {len(problems) - 20} weitere")

    return 1 if problems else 0


if __name__ == "__main__":
    sys.exit(main())
