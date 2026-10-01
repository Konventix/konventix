"""Event-Setup zwischen zwei Konventix-Umgebungen tragen (Spec §5.6).

Es gibt keinen `setup`-Endpunkt: die Architekturregel erlaubt einem Modul keine
Actions anderer Module. Der Client setzt zusammen, was die Konsole von Hand
tut — Kategorien, Sitzplan, Grants der Ticketarten, Kontingente:

  export_setup()  liest eine Umgebung (Staging) und schreibt eine Datei, in der
                  alle Kategorie-ULIDs durch Slugs ersetzt sind (ULIDs gelten
                  nur in ihrer Umgebung).
  apply_setup()   legt das in der Zielumgebung an, Kategorien zuerst, dann
                  Sitzplan, Grants, Kontingente, und exportiert danach noch
                  einmal: 0 Abweichungen oder Abbruch.

Was die API nicht hergibt, steht im Runbook ("Was der Export nicht sieht"):
`resource-types` listet nur slug/name/mode, `registration-types` nicht Genehmigung,
Zahlungsfrist, Verkaufsfenster. Neue Kategorien bekommen deshalb Vorgabewerte
(DEFAULT_CATEGORY), die Ticketart-Updates nehmen den Rest aus dem Auszug der
Migration (events.ndjson), und der Plan-Import ist nicht idempotent (kein
Listen-Endpunkt): welche Plaene schon angelegt wurden, merkt sich eine Zustandsdatei.
"""

from __future__ import annotations

import hashlib
import json
from pathlib import Path
from typing import Any, Callable

from api import Client

SETUP_VERSION = 1
TOKENS = ["chart-1", "chart-2", "chart-3", "chart-4", "chart-5", "accent", "success", "warning", "danger"]
DEFAULT_CATEGORY = {"holdMinutes": 0, "description": None, "symbol": None, "defaultShape": None}
TERMS_DAYS = 14  # wie ImportRegistrationType::TERMS_DAYS


class SetupMismatch(Exception):
    pass


# -- Export ------------------------------------------------------------------

def _translate_grant(grant: dict, slug_of: dict[str, str]) -> dict:
    result = dict(grant)

    def slug(ulid: str) -> str:
        if ulid not in slug_of:
            raise SetupMismatch(f"Grant verweist auf die Kategorie {ulid}, die kein Event der Auswahl kennt")
        return slug_of[ulid]

    if result.get("resourceTypeId"):
        result["resourceTypeId"] = slug(result["resourceTypeId"])
    if result.get("resourceTypeIds"):
        result["resourceTypeIds"] = sorted(slug(u) for u in result["resourceTypeIds"])
    return result


def _grant_key(grant: dict) -> str:
    return json.dumps(grant, sort_keys=True)


def normalise_document(document: dict, slug_of: dict[str, str]) -> dict:
    copy = json.loads(json.dumps(document))
    for element in copy.get("elements", []):
        ulid = element.get("resourceTypeId")
        if ulid:
            if ulid not in slug_of:
                raise SetupMismatch(f"Der Plan verweist auf die Kategorie {ulid}, die das Event nicht kennt")
            element["resourceTypeId"] = slug_of[ulid]
    return copy


def export_setup(client: Client, events: list[str], plans: dict[str, str], plan_name: str = "Mensa") -> dict:
    brand = client.brand
    event_ids: dict[str, str] = {}
    for slug in events:
        row = client.find(f"brands/{brand}/events", "slug", slug)
        if row is None:
            raise SetupMismatch(f"Das Event {slug!r} gibt es auf {client.base} nicht")
        event_ids[slug] = row["id"]

    slug_of: dict[str, str] = {}       # Kategorie-ULID -> Slug
    category_of: dict[str, dict] = {}  # Kategorie-ULID -> {event, slug}
    type_of: dict[str, dict] = {}      # Ticketart-ULID -> {event, name}
    out_events: dict[str, dict] = {}
    raw_types: dict[str, list[dict]] = {}

    for slug, eid in event_ids.items():
        categories = sorted(client.pages(f"brands/{brand}/events/{eid}/resource-types"), key=lambda c: c["slug"])
        for category in categories:
            slug_of[category["id"]] = category["slug"]
            category_of[category["id"]] = {"event": slug, "slug": category["slug"]}
        out_events[slug] = {"categories": [{"slug": c["slug"], "name": c["name"], "mode": c["mode"]} for c in categories]}
        raw_types[slug] = list(client.pages(f"brands/{brand}/events/{eid}/registration-types"))
        for row in raw_types[slug]:
            type_of[row["id"]] = {"event": slug, "name": row["name"]}

    for slug in event_ids:
        types = []
        for row in sorted(raw_types[slug], key=lambda r: r["name"]):
            grants = sorted((_translate_grant(g, slug_of) for g in row["grants"]), key=_grant_key)
            types.append({"name": row["name"], "grants": grants})
        out_events[slug]["types"] = types

        plan_id = plans.get(slug)
        out_events[slug]["plan"] = None if plan_id is None else {
            "name": plan_name,
            "document": normalise_document(client.get(f"brands/{brand}/plans/{plan_id}/document"), slug_of),
        }

    quotas = []
    for quota in client.pages(f"brands/{brand}/quotas"):
        linked = [type_of[t] for t in quota["registrationTypeIds"] if t in type_of]
        category = category_of.get(quota["resourceTypeId"]) if quota["resourceTypeId"] else None
        if not linked and category is None:
            continue
        quotas.append({
            "name": quota["name"],
            "capacity": quota["capacity"],
            "category": category,
            "types": sorted(linked, key=lambda t: (t["event"], t["name"])),
        })
    quotas.sort(key=lambda q: q["name"])

    return {"version": SETUP_VERSION, "events": out_events, "quotas": quotas}


# -- Vergleich ----------------------------------------------------------------

def diff(left: Any, right: Any, path: str = "") -> list[str]:
    if isinstance(left, dict) and isinstance(right, dict):
        found = []
        for key in sorted(set(left) | set(right)):
            if key not in left:
                found.append(f"{path}/{key}: fehlt in der Eingabe")
            elif key not in right:
                found.append(f"{path}/{key}: fehlt im Ziel")
            else:
                found += diff(left[key], right[key], f"{path}/{key}")
        return found
    if isinstance(left, list) and isinstance(right, list):
        if len(left) != len(right):
            return [f"{path}: {len(left)} Eintraege in der Eingabe, {len(right)} im Ziel"]
        return [d for i, (a, b) in enumerate(zip(left, right)) for d in diff(a, b, f"{path}[{i}]")]
    return [] if left == right else [f"{path}: Eingabe {json.dumps(left)[:80]} / Ziel {json.dumps(right)[:80]}"]


# -- Apply ---------------------------------------------------------------------

def type_update_body(target: dict, extract: dict, event_id: str, grants: list[dict]) -> dict:
    """Der volle PUT-Koerper einer Ticketart: Zustand des Ziels + Rest aus dem Auszug."""
    return {
        "eventId": event_id,
        "name": target["name"],
        "visibility": target["visibility"],
        "approval": "none",
        "settlement": target["settlement"],
        "confirmationGate": "on_submit",
        "termsDays": TERMS_DAYS,
        "maxQuantityPerRegistration": extract.get("max_per_registration"),
        "grants": grants,
        "priceDeclaration": {"unitAmountNet": target["unitAmountNet"], "taxClass": target["taxClass"], "display": "gross"},
        "quotaIds": target["quotaIds"],
        "entryConditionIds": [],
        "alternativeRegistrationTypeId": None,
        "salesStart": extract.get("sales_start"),
        "salesEnd": extract.get("sales_end"),
    }


def apply_setup(client: Client, setup: dict, extract_events: list[dict], *, dry_run: bool, state_path: Path | None,
                say: Callable[[str], None] = print) -> None:
    brand = client.brand
    if setup.get("version") != SETUP_VERSION:
        raise SetupMismatch(f"Unbekannte Setup-Version {setup.get('version')!r}")

    state = json.loads(state_path.read_text()) if state_path and state_path.exists() else {"plans": {}}
    extract_types = {(e["slug"], t["name"]): t for e in extract_events for t in e["types"]}
    event_ids: dict[str, str] = {}
    category_ids: dict[tuple[str, str], str] = {}
    type_ids: dict[tuple[str, str], str] = {}
    complete: dict[str, bool] = {}

    for slug, wanted in setup["events"].items():
        row = client.find(f"brands/{brand}/events", "slug", slug)
        if row is None:
            if dry_run:
                say(f"skipped in dry run: event {slug} does not exist on the target yet (a dry pass creates nothing)")
                complete[slug] = False
                continue
            raise SetupMismatch(f"Event {slug!r} fehlt im Ziel; Schritt 5 zuerst")
        eid = event_ids[slug] = row["id"]
        complete[slug] = True

        existing = {c["slug"]: c for c in client.pages(f"brands/{brand}/events/{eid}/resource-types")}
        for index, category in enumerate(wanted["categories"]):
            have = existing.get(category["slug"])
            if have is not None:
                if (have["name"], have["mode"]) != (category["name"], category["mode"]):
                    raise SetupMismatch(f"Kategorie {slug}/{category['slug']} existiert mit anderem Namen oder Modus")
                continue
            body = {**DEFAULT_CATEGORY, **category, "token": TOKENS[index % len(TOKENS)], "sortOrder": index}
            client.post(f"brands/{brand}/events/{eid}/resource-types", body, dry_run=dry_run,
                        idem_key=None if dry_run else f"setup-category-{slug}-{category['slug']}")
            say(f"{'dry run: ' if dry_run else ''}category {slug}/{category['slug']} created")
            if dry_run:
                complete[slug] = False

        if not complete[slug]:
            say(f"skipped in dry run: grants, quotas and plan of {slug} need the categories a dry pass does not keep")
            continue

        for category in client.pages(f"brands/{brand}/events/{eid}/resource-types"):
            category_ids[(slug, category["slug"])] = category["id"]
        targets = {t["name"]: t for t in client.pages(f"brands/{brand}/events/{eid}/registration-types")}
        for target in targets.values():
            type_ids[(slug, target["name"])] = target["id"]

        for wanted_type in wanted["types"]:
            target = targets.get(wanted_type["name"])
            if target is None:
                raise SetupMismatch(f"Ticketart {slug}/{wanted_type['name']} fehlt im Ziel")
            translated = []
            for grant in wanted_type["grants"]:
                grant = dict(grant)
                if grant.get("resourceTypeId"):
                    grant["resourceTypeId"] = category_ids[(slug, grant["resourceTypeId"])]
                if grant.get("resourceTypeIds"):
                    grant["resourceTypeIds"] = [category_ids[(slug, s)] for s in grant["resourceTypeIds"]]
                translated.append(grant)

            current = sorted((_translate_grant(g, {v: k[1] for k, v in category_ids.items() if k[0] == slug}) for g in target["grants"]), key=_grant_key)
            if current == sorted(wanted_type["grants"], key=_grant_key):
                continue
            if dry_run:
                say(f"skipped in dry run: PUT registration-types/{slug}/{wanted_type['name']} (the route cannot run dry)")
                continue
            extract = extract_types.get((slug, wanted_type["name"]))
            if extract is None:
                raise SetupMismatch(f"Ticketart {slug}/{wanted_type['name']} steht nicht im Auszug (events.ndjson)")
            client.put(f"brands/{brand}/registration-types/{target['id']}", type_update_body(target, extract, eid, translated))
            say(f"registration type {slug}/{wanted_type['name']}: grants set")

        plan = wanted.get("plan")
        if plan is not None:
            if dry_run:
                say(f"skipped in dry run: seat plan import for {slug} (the route cannot run dry)")
            elif slug in state["plans"]:
                say(f"seat plan {slug}: already imported as {state['plans'][slug]}")
            else:
                document = json.loads(json.dumps(plan["document"]))
                used = {e["resourceTypeId"] for e in document.get("elements", []) if e.get("resourceTypeId")}
                digest = hashlib.sha256(json.dumps(document, sort_keys=True).encode()).hexdigest()[:16]
                created = client.post(f"brands/{brand}/events/{eid}/plans",
                                      {"name": plan["name"], "document": document, "categoryMap": {s: s for s in sorted(used | {c["slug"] for c in wanted["categories"]})}},
                                      idem_key=f"setup-plan-{slug}-{digest}")
                state["plans"][slug] = created["data"]["id"]
                if state_path:
                    state_path.write_text(json.dumps(state, indent=1))
                say(f"seat plan {slug}: imported as {created['data']['id']} (draft; publishing stays manual)")

    # Kontingente: nach den Ticketarten, damit ihre ULIDs stehen.
    existing_quotas = {q["name"]: q for q in client.pages(f"brands/{brand}/quotas")}
    for quota in setup["quotas"]:
        slugs_needed = {quota["category"]["event"]} if quota["category"] else set()
        slugs_needed |= {t["event"] for t in quota["types"]}
        if not all(complete.get(s) for s in slugs_needed):
            say(f"skipped in dry run: quota {quota['name']} needs events or categories that do not exist yet")
            continue
        have = existing_quotas.get(quota["name"])
        if have is None:
            category = quota["category"]
            body = {"name": quota["name"], "capacity": quota["capacity"],
                    "resourceTypeId": category_ids[(category["event"], category["slug"])] if category else None}
            created = client.post(f"brands/{brand}/quotas", body, dry_run=dry_run,
                                  idem_key=None if dry_run else f"setup-quota-{quota['name']}")
            say(f"{'dry run: ' if dry_run else ''}quota {quota['name']} created")
            if dry_run:
                continue
            have = created["data"]
        elif have["capacity"] != quota["capacity"]:
            raise SetupMismatch(f"Kontingent {quota['name']!r} existiert mit Kapazitaet {have['capacity']}, erwartet {quota['capacity']} "
                                "(die API hat kein Update; in der Konsole angleichen)")
        wanted_ids = sorted(type_ids[(t["event"], t["name"])] for t in quota["types"])
        if sorted(have.get("registrationTypeIds") or []) == wanted_ids:
            continue
        client.put(f"brands/{brand}/quotas/{have['id']}/registration-types", {"registrationTypes": wanted_ids}, dry_run=dry_run)
        say(f"{'dry run: ' if dry_run else ''}quota {quota['name']}: {len(wanted_ids)} types linked")

    if dry_run:
        say("dry run: no final comparison (nothing was kept)")
        return

    final = export_setup(client, list(setup["events"]), dict(state["plans"]),
                         next((p["name"] for e in setup["events"].values() if (p := e.get("plan"))), "Mensa"))
    differences = diff(setup, final)
    if differences:
        raise SetupMismatch("The target differs from the input after the apply:\n  " + "\n  ".join(differences[:30]))
    say(f"final export equals the input: 0 differences ({len(setup['events'])} event(s), {len(setup['quotas'])} quota(s))")


def read_ndjson(path: str) -> list[dict]:
    return [json.loads(line) for line in Path(path).read_text(encoding="utf-8").splitlines() if line.strip()]
