"""A stateful fake of the setup-relevant /v1 endpoints (categories, types, quotas, plans).

Used to run export -> apply -> final export without any real host. Mirrors the
server rules the setup code relies on: dry-run unsupported on PUT types and plans,
dry-run rolls back, plan import translates category slugs through categoryMap.
"""

from __future__ import annotations

import copy
import itertools
import re


def problem(status, code, detail=""):
    return status, {"type": "about:blank", "title": code, "status": status, "code": code, "detail": detail}


class Fake:
    def __init__(self, events=("sx31",), brand="sxlan"):
        self.brand = brand
        self.ids = itertools.count(1)
        self.events = {slug: {"id": self.new_id("EV"), "slug": slug} for slug in events}
        self.categories: dict[str, list[dict]] = {e["id"]: [] for e in self.events.values()}
        self.types: dict[str, list[dict]] = {e["id"]: [] for e in self.events.values()}
        self.quotas: list[dict] = []
        self.plans: dict[str, dict] = {}
        self.writes: list[str] = []

    def new_id(self, prefix="X"):
        return f"{prefix}{next(self.ids):024d}"

    def add_type(self, event, name, grants=(), visibility="link", settlement="external"):
        row = {"id": self.new_id("TY"), "reference": None, "name": name, "unitAmountNet": "35.00", "taxClass": "standard",
               "settlement": settlement, "visibility": visibility, "grants": [dict(g) for g in grants], "quotaIds": []}
        self.types[self.events[event]["id"]].append(row)
        return row

    def add_category(self, event, slug, name, mode="unit"):
        row = {"id": self.new_id("CA"), "slug": slug, "name": name, "mode": mode}
        self.categories[self.events[event]["id"]].append(row)
        return row

    def add_quota(self, name, capacity, category_id=None, type_ids=()):
        row = {"id": self.new_id("QU"), "name": name, "capacity": capacity, "consumed": 0, "resourceTypeId": category_id,
               "registrationTypeIds": list(type_ids)}
        self.quotas.append(row)
        return row

    def add_plan(self, event, document, name="Mensa"):
        pid = self.new_id("PL")
        self.plans[pid] = {"event": event, "name": name, "document": copy.deepcopy(document)}
        return pid

    # -- routing -------------------------------------------------------------

    def __call__(self, request):
        path = request.path
        dry = request.query.get("dryRun") == "true"
        prefix = f"brands/{self.brand}/"
        if not path.startswith(prefix):
            return None
        rest = path[len(prefix):]

        if request.method == "GET" and rest == "events":
            return 200, {"data": list(self.events.values()), "meta": {"count": len(self.events)}, "links": {"next": None}}

        if match := re.fullmatch(r"events/(\w+)/resource-types", rest):
            eid = match.group(1)
            if request.method == "GET":
                return self.listing(self.categories[eid])
            if request.method == "POST":
                body = request.body
                if any(c["slug"] == body["slug"] for c in self.categories[eid]):
                    return problem(409, "http_409", "exists")  # the setup must not POST an existing slug
                if not dry:
                    self.categories[eid].append({"id": self.new_id("CA"), "slug": body["slug"], "name": body["name"], "mode": body["mode"]})
                    self.writes.append(f"category {body['slug']}")
                return 201, {"data": {"id": "dry", "slug": body["slug"], "name": body["name"], "mode": body["mode"]}}

        if match := re.fullmatch(r"events/(\w+)/registration-types", rest):
            return self.listing(self.types[match.group(1)])

        if (match := re.fullmatch(r"registration-types/(\w+)", rest)) and request.method == "PUT":
            if dry:
                return problem(400, "dry_run_unsupported")
            tid = match.group(1)
            row = next(t for ts in self.types.values() for t in ts if t["id"] == tid)
            for required in ("approval", "confirmationGate", "termsDays", "priceDeclaration", "quotaIds", "salesStart"):
                assert required in request.body, required
            row["grants"] = request.body["grants"]
            self.writes.append(f"type {row['name']}")
            return 200, {"data": row}

        if rest == "quotas":
            if request.method == "GET":
                return self.listing(self.quotas)
            if request.method == "POST":
                if not dry:
                    row = self.add_quota(request.body["name"], request.body["capacity"], request.body["resourceTypeId"])
                    self.writes.append(f"quota {row['name']}")
                    return 201, {"data": row}
                return 201, {"data": {"id": "dry", **request.body, "consumed": 0}}

        if match := re.fullmatch(r"quotas/(\w+)/registration-types", rest):
            if not dry:
                quota = next(q for q in self.quotas if q["id"] == match.group(1))
                quota["registrationTypeIds"] = sorted(request.body["registrationTypes"])
                self.writes.append(f"quota-link {quota['name']}")
                return 200, {"data": quota}
            return 200, {"data": {}}

        if (match := re.fullmatch(r"events/(\w+)/plans", rest)) and request.method == "POST":
            if dry:
                return problem(400, "dry_run_unsupported")
            eid = match.group(1)
            slugs = {c["slug"]: c["id"] for c in self.categories[eid]}
            document = copy.deepcopy(request.body["document"])
            for element in document["elements"]:
                element["resourceTypeId"] = slugs[request.body["categoryMap"][element["resourceTypeId"]]]
            pid = self.add_plan(eid, document, request.body["name"])
            self.writes.append("plan")
            return 201, {"data": {"id": pid, "name": request.body["name"]}}

        if match := re.fullmatch(r"plans/(\w+)/document", rest):
            return 200, self.plans[match.group(1)]["document"]

        return None

    @staticmethod
    def listing(rows):
        return 200, {"data": copy.deepcopy(rows), "meta": {"count": len(rows)}, "links": {"next": None}}
