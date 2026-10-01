import pytest

from api import ApiError, Client
from maps import build_maps

EVENTS = [{"legacy_id": 9, "slug": "sx31", "types": [{"legacy_id": 55, "name": "Standard"}, {"legacy_id": "staff:9", "name": "Crew"}]}]


def client(stub):
    return Client(stub.url, "kvx_x", sleep=lambda s: None)


def routes(stub, with_crew=True):
    stub.route("GET", "brands/sxlan/imports/accounts", (200, {"data": [
        {"reference": "user:973", "id": "U973", "username": "mk"}, {"reference": "other:1", "id": "Z", "username": "z"}],
        "meta": {"count": 2}, "links": {"next": None}}))
    stub.route("GET", "brands/sxlan/events", (200, {"data": [{"id": "E9", "slug": "sx31"}], "meta": {"count": 1}, "links": {"next": None}}))
    types = [{"id": "T55", "reference": "type:55", "name": "Standard"}] + ([{"id": "TC", "reference": "type:staff:9", "name": "Crew"}] if with_crew else [])
    stub.route("GET", "brands/sxlan/events/E9/registration-types", (200, {"data": types, "meta": {"count": len(types)}, "links": {"next": None}}))


def test_maps_use_the_references_the_imports_recorded(stub):
    routes(stub)
    users, lines = build_maps(client(stub), EVENTS)
    assert users == ["973\tU973\tmk\texisting"]
    assert lines == ["event\t9\tE9\tsx31", "type\t55\tT55\tStandard", "type\tstaff:9\tTC\tCrew"]


def test_a_type_missing_on_the_target_is_a_hard_stop(stub):
    routes(stub, with_crew=False)
    with pytest.raises(ApiError, match="Crew"):
        build_maps(client(stub), EVENTS)
