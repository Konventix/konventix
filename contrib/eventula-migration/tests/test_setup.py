import json

import pytest

from api import Client
from fake_konventix import Fake
from setup_lib import SetupMismatch, apply_setup, diff, export_setup

SEAT = {"kind": "seating", "role": "Normal", "quantity": 1, "seatingMode": "pick", "resourceTypeId": None}
ADMISSION = {"kind": "admission", "role": "participant", "quantity": 1}

EXTRACT = [{"slug": "sx31", "types": [
    {"name": "Standard", "max_per_registration": 2, "sales_start": "2026-06-01 00:00:00", "sales_end": None},
    {"name": "+1 Tisch", "max_per_registration": None, "sales_start": None, "sales_end": None}]}]


def staging():
    """A staging with the hand-built SX31 setup: two categories, a plan, grants and a quota."""
    fake = Fake()
    seats = fake.add_category("sx31", "sitz", "Sitzplatz")
    tables = fake.add_category("sx31", "tisch", "Tisch")
    standard = fake.add_type("sx31", "Standard", [ADMISSION, {**SEAT, "resourceTypeIds": [seats["id"]]}], visibility="public", settlement="instant")
    extra = fake.add_type("sx31", "+1 Tisch", [{**SEAT, "resourceTypeIds": [tables["id"], seats["id"]], "quantity": 1}])
    fake.add_quota("Sitzplätze", 160, seats["id"], [standard["id"], extra["id"]])
    plan = fake.add_plan("sx31", {"schema": "konventix.plan/v1", "elements": [
        {"id": "a", "resourceTypeId": seats["id"], "x": 0}, {"id": "b", "resourceTypeId": tables["id"], "x": 1}]})
    return fake, plan


def target():
    """A target as the migration leaves it: events and types imported, no setup yet."""
    fake = Fake()
    fake.add_type("sx31", "Standard", [ADMISSION], visibility="link", settlement="external")
    fake.add_type("sx31", "+1 Tisch", [], visibility="link", settlement="external")
    return fake


def client_for(stub, fake):
    stub.fallback = fake
    return Client(stub.url, "kvx_" + "t" * 48, sleep=lambda s: None)


def test_export_replaces_every_category_ulid_with_a_slug(stub):
    fake, plan = staging()
    setup = export_setup(client_for(stub, fake), ["sx31"], {"sx31": plan})
    text = json.dumps(setup)
    assert "CA0" not in text  # no category ULID left anywhere, grants and plan included
    event = setup["events"]["sx31"]
    assert [c["slug"] for c in event["categories"]] == ["sitz", "tisch"]
    standard = next(t for t in event["types"] if t["name"] == "Standard")
    assert {"kind": "seating", "role": "Normal", "quantity": 1, "seatingMode": "pick", "resourceTypeId": None, "resourceTypeIds": ["sitz"]} in standard["grants"]
    assert {e["resourceTypeId"] for e in event["plan"]["document"]["elements"]} == {"sitz", "tisch"}
    assert setup["quotas"] == [{"name": "Sitzplätze", "capacity": 160, "category": {"event": "sx31", "slug": "sitz"},
                                "types": [{"event": "sx31", "name": "+1 Tisch"}, {"event": "sx31", "name": "Standard"}]}]


def test_apply_builds_the_setup_on_the_target_and_the_final_export_matches(stub, tmp_path):
    source, plan = staging()
    setup = export_setup(client_for(stub, source), ["sx31"], {"sx31": plan})

    fake = target()
    lines = []
    apply_setup(client_for(stub, fake), setup, EXTRACT, dry_run=False, state_path=tmp_path / "state.json", say=lines.append)

    assert sorted(c["slug"] for c in fake.categories[fake.events["sx31"]["id"]]) == ["sitz", "tisch"]
    assert fake.writes.count("plan") == 1
    assert any("0 differences" in line for line in lines)
    # A visibility and settlement the migration set stay what the target had: the PUT must not undo them.
    assert {t["visibility"] for t in fake.types[fake.events["sx31"]["id"]]} == {"link"}


def test_apply_twice_changes_nothing_the_second_time(stub, tmp_path):
    source, plan = staging()
    setup = export_setup(client_for(stub, source), ["sx31"], {"sx31": plan})
    fake = target()
    state = tmp_path / "state.json"
    apply_setup(client_for(stub, fake), setup, EXTRACT, dry_run=False, state_path=state, say=lambda s: None)
    first = list(fake.writes)
    apply_setup(client_for(stub, fake), setup, EXTRACT, dry_run=False, state_path=state, say=lambda s: None)
    assert fake.writes == first  # no category, grant, quota or plan written again


def test_dry_run_writes_nothing_and_skips_the_routes_that_cannot_run_dry(stub, tmp_path):
    source, plan = staging()
    setup = export_setup(client_for(stub, source), ["sx31"], {"sx31": plan})
    fake = target()
    lines = []
    apply_setup(client_for(stub, fake), setup, EXTRACT, dry_run=True, state_path=tmp_path / "s.json", say=lines.append)
    assert fake.writes == []
    assert not any(r.method == "PUT" and "registration-types/" in r.path and "quotas" not in r.path for r in stub.requests)
    assert not any(r.path.endswith("/plans") for r in stub.requests)
    assert any("skipped in dry run" in line for line in lines)


def test_a_target_that_differs_after_the_apply_is_a_hard_stop(stub, tmp_path):
    source, plan = staging()
    setup = export_setup(client_for(stub, source), ["sx31"], {"sx31": plan})
    fake = target()
    # The target already has a quota of that name with another capacity: the API has no update, so refuse.
    fake.add_quota("Sitzplätze", 100)
    with pytest.raises(SetupMismatch, match="Kapazitaet 100"):
        apply_setup(client_for(stub, fake), setup, EXTRACT, dry_run=False, state_path=tmp_path / "s.json", say=lambda s: None)


def test_diff_names_the_path_of_each_difference():
    assert diff({"a": [1, {"b": 2}]}, {"a": [1, {"b": 3}]}) == ["/a[1]/b: Eingabe 2 / Ziel 3"]
    assert diff({"a": 1}, {"a": 1, "b": 2}) == ["/b: fehlt in der Eingabe"]
    assert diff([1], [1, 2]) == [": 1 Eintraege in der Eingabe, 2 im Ziel"]


def test_final_export_that_differs_from_the_input_stops(stub, tmp_path):
    source, plan = staging()
    setup = export_setup(client_for(stub, source), ["sx31"], {"sx31": plan})
    fake = target()

    def lossy(request):
        # The server "accepts" the grants PUT but keeps nothing.
        if request.method == "PUT" and request.path.startswith("brands/sxlan/registration-types/"):
            return 200, {"data": {}}
        return fake(request)

    stub.fallback = lossy
    api = Client(stub.url, "kvx_" + "t" * 48, sleep=lambda s: None)
    with pytest.raises(SetupMismatch, match="differs from the input"):
        apply_setup(api, setup, EXTRACT, dry_run=False, state_path=tmp_path / "s.json", say=lambda s: None)
