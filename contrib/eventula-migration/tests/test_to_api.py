import json

import pytest

from to_api import (
    account_payload,
    buyer_references,
    chunks,
    consent_item,
    event_payload,
    order_payload,
    registration_payload,
    type_payload,
    utc,
    venue_payload,
)


def test_account_payload_keeps_hash_and_lowercases_nothing_itself():
    row = {"legacy_id": 973, "username": "mawiguko", "name": "Markus K", "email": "Markus@Example.test",
           "password": "$2y$10$" + "a" * 53, "created_at": "2021-12-14 21:57:56", "steam_id": "7656", "steam_nickname": "mk",
           "steam_avatar": None, "brand_admin": True}
    payload = account_payload(row)
    assert payload["reference"] == "user:973"
    assert payload["email"] == "Markus@Example.test"  # the server lowercases
    assert payload["createdAt"] == "2021-12-14T21:57:56Z"
    assert payload["steam"]["providerUserId"] == "7656"
    assert payload["roles"] == ["platform.brand-admin"]


def test_account_without_steam_email_or_admin():
    row = {"legacy_id": 5, "username": "anna", "name": "Anna", "email": None, "password": None,
           "created_at": "2022-01-02 03:04:05", "steam_id": None, "steam_nickname": None,
           "steam_avatar": None, "brand_admin": False}
    payload = account_payload(row)
    assert payload["email"] is None and payload["passwordHash"] is None
    assert payload["steam"] is None
    assert payload["roles"] == []


def test_sales_split_into_registrations_and_one_order():
    group = {"kind": "order", "purchase_id": 560, "buyer": "01B", "at": "2025-10-31 09:12:00", "provider": "paypal",
             "transaction_id": "PAYID-1", "tickets": [
                 {"ticket_id": 503, "holder": "01H", "type_key": "55", "unit_amount": "52.00", "type": "01T"}]}
    regs = registration_payload(group, account_ref={"01H": "user:919"}, type_ref={"55": "type:55"})
    order = order_payload(group, account_ref={"01B": "user:902"}, labels={"55": "Standard + Tasse"})
    assert regs[0]["reference"] == "ticket:503" and regs[0]["paymentStatus"] == "paid"
    assert order["reference"] == "purchase:560" and order["expectedGross"] == "52.00"
    assert order["lines"][0]["registration"] == "ticket:503"


def test_registration_times_are_utc_with_z_and_unpaid_without_order():
    group = {"kind": "no_order", "purchase_id": None, "at": "2025-10-01 08:00:00",
             "tickets": [{"ticket_id": 9, "holder": "01H", "type_key": "staff:9", "unit_amount": "0.00", "type": "01S"}]}
    regs = registration_payload(group, account_ref={"01H": "user:1"}, type_ref={"staff:9": "type:staff:9"})
    assert regs == [{"reference": "ticket:9", "account": "user:1", "registrationType": "type:staff:9",
                     "at": "2025-10-01T08:00:00Z", "paymentStatus": "none"}]


def test_order_sums_lines_exactly_with_decimals():
    tickets = [{"ticket_id": i, "holder": "01H", "type_key": "1", "unit_amount": "0.10", "type": "T"} for i in range(3)]
    tickets.append({"ticket_id": 99, "holder": "01H", "type_key": "2", "unit_amount": "13.37", "type": "T"})
    group = {"kind": "order", "purchase_id": 1, "buyer": "01B", "at": "2024-05-05 05:05:05", "provider": "cash",
             "transaction_id": None, "tickets": tickets}
    order = order_payload(group, account_ref={"01B": "user:2"}, labels={"1": "A", "2": "B"})
    assert order["expectedGross"] == "13.67"
    assert order["transactionId"] is None and order["provider"] == "cash"
    assert [line["taxClass"] for line in order["lines"]] == ["standard"] * 4


def test_unknown_account_or_type_is_an_error_not_a_guess():
    group = {"kind": "order", "purchase_id": 1, "buyer": "01B", "at": "2024-05-05 05:05:05", "provider": "cash",
             "transaction_id": None, "tickets": [{"ticket_id": 1, "holder": "01X", "type_key": "1", "unit_amount": "1.00", "type": "T"}]}
    with pytest.raises(ValueError, match="01X"):
        registration_payload(group, account_ref={}, type_ref={"1": "type:1"})
    with pytest.raises(ValueError, match="01B"):
        order_payload(group, account_ref={}, labels={"1": "A"})


def test_utc_converts_mysql_timestamps_and_refuses_junk():
    assert utc("2021-12-14 21:57:56") == "2021-12-14T21:57:56Z"
    assert utc("2021-12-14T21:57:56Z") == "2021-12-14T21:57:56Z"
    assert utc(None) is None and utc("") is None and utc("0000-00-00 00:00:00") is None
    with pytest.raises(ValueError):
        utc("14.12.2021")


def test_event_payload_keeps_wall_clock_in_the_event_zone():
    row = {"legacy_id": 9, "name": "SX31", "slug": "sx31", "starts_at": "2026-11-06 18:00:00", "ends_at": "2026-11-08 12:00:00",
           "description": None, "state": "published"}
    payload = event_payload(row)
    assert payload["reference"] == "event:9"
    assert payload["timezone"] == "Europe/Berlin"
    assert payload["startsAt"] == "2026-11-06 18:00:00" and payload["endsAt"] == "2026-11-08 12:00:00"
    assert payload["visibility"] == "unlisted" and payload["state"] == "published"


def test_type_payload_external_settlement_and_grants():
    base = {"legacy_id": 55, "name": "Standard", "admission": True, "unit_amount_net": "45.00",
            "sales_start": "2026-06-01 00:00:00", "sales_end": None, "max_per_registration": 2}
    payload = type_payload(base)
    assert payload["reference"] == "type:55"
    assert payload["settlement"] == "external" and payload["visibility"] == "link"
    assert payload["approval"] == "none" and payload["confirmationGate"] == "on_submit"
    assert payload["unitAmountNet"] == "45.00" and payload["taxClass"] == "standard"
    assert payload["grants"] == [{"kind": "admission", "role": "participant", "quantity": 1}]
    assert payload["maxQuantityPerRegistration"] == 2
    extra = type_payload({**base, "legacy_id": 5, "admission": False})
    assert extra["grants"] == []
    synthetic = type_payload({**base, "legacy_id": "staff:2"})
    assert synthetic["reference"] == "type:staff:2"


def test_venue_payload():
    venue = {"legacy_id": 1, "name": "Mensa", "slug": "mensa", "address_line1": "Zur Schwedenschanze 15",
             "address_line2": "Hochschule Stralsund", "postal_code": "18435", "city": "Stralsund", "country_code": "DE"}
    assert venue_payload(venue) == {"name": "Mensa", "slug": "mensa", "addressLine1": "Zur Schwedenschanze 15",
                                    "addressLine2": "Hochschule Stralsund", "postalCode": "18435", "city": "Stralsund",
                                    "countryCode": "DE"}


def test_chunks_cap_at_500():
    items = list(range(1203))
    parts = list(chunks(items, 500))
    assert [len(p) for p in parts] == [500, 500, 203]
    assert [x for p in parts for x in p] == items
    with pytest.raises(ValueError):
        list(chunks(items, 501))


def test_buyers_are_the_distinct_payers_of_orders_only():
    groups = [
        {"kind": "order", "buyer": "01B", "tickets": []},
        {"kind": "order", "buyer": "01B", "tickets": []},
        {"kind": "order", "buyer": "01C", "tickets": []},
        {"kind": "no_order", "tickets": []},
    ]
    assert buyer_references(groups, {"01B": "user:2", "01C": "user:3"}) == ["user:2", "user:3"]


def test_consent_item_shape():
    item = consent_item("terms", "2026-10-01T10:00:00Z", ["user:1", "user:2"])
    assert item == {"policy": "terms", "version": "current", "grantedAt": "2026-10-01T10:00:00Z",
                    "accounts": ["user:1", "user:2"]}
    json.dumps(item)


def test_policy_version_payload_is_repeatable_through_its_reference():
    from to_api import policy_version_payload

    payload = policy_version_payload("# AGB\n", "1.0", True, "contract", "registration-terms")
    assert payload == {"version": "1.0", "contentMarkdown": "# AGB\n", "requiresConsent": True, "lawfulBasis": "contract",
                       "reference": "eventula:registration-terms:1.0", "source": "eventula"}


# -- help (FAQ) ---------------------------------------------------------------------------------------

from to_api import help_category_payload, help_entry_payload


def test_category_payload_maps_status_and_reference():
    row = {"legacy_id": 1, "name": "FAQ", "slug": "faq", "description": "", "status": "PUBLISHED", "position": 0}
    assert help_category_payload(row) == {"reference": "eventula:help-category:1", "title": "FAQ", "slug": "faq",
                                           "description": None, "position": 0, "published": True}


def test_entry_payload_follows_its_category_and_keeps_images():
    row = {"legacy_id": 14, "category_id": 1, "category_status": "DRAFT", "display_name": "Wie komme ich hin?",
           "nice_name": "wie-komme-ich-hin", "position": 3}
    payload = help_entry_payload(row, "Text\n", [{"name": "plan.png", "contentBase64": "AAAA", "alt": ""}])
    assert payload["reference"] == "eventula:help-entry:14"
    assert payload["categoryReference"] == "eventula:help-category:1"
    assert payload["published"] is False and payload["visibility"] == "public"
    assert payload["slug"] == "wie-komme-ich-hin" and payload["position"] == 3
    assert payload["images"][0]["name"] == "plan.png"


def test_an_unusable_nice_name_stops_instead_of_leaving_the_slug_to_the_server():
    row = {"legacy_id": 15, "category_id": 1, "category_status": "PUBLISHED", "display_name": "Äh?", "nice_name": "Äh Was!", "position": 0}
    with pytest.raises(SystemExit, match="Äh Was!"):
        help_entry_payload(row, "x", [])
    with pytest.raises(SystemExit):
        help_entry_payload({**row, "nice_name": ""}, "x", [])


def test_an_unusable_category_slug_stops_the_payload():
    row = {"legacy_id": 1, "name": "FAQ", "slug": None, "description": "", "status": "PUBLISHED", "position": 0}
    with pytest.raises(SystemExit):
        help_category_payload(row)
