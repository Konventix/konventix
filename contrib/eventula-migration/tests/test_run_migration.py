"""run-migration.sh against a stub API on loopback: the hard stops are real, not asserted on paper.

No docker, no host: steps 2-10 only talk to the stub; step 1 (dump, extracts) is covered by
the extractors' own run and is left out with --from.
"""

import base64
import json
import os
import shutil
import subprocess
import sys
from pathlib import Path

import pytest

SCRIPT = Path(__file__).resolve().parent.parent / "run-migration.sh"
TOKEN = "kvx_" + "w" * 48

USERS = [
    {"legacy_id": 1, "name": "Ada", "username": "ada", "email": "ada@example.test", "password": "$2y$10$" + "a" * 53,
     "created_at": "2022-01-01 10:00:00", "steam_id": "7656", "steam_nickname": "ada", "steam_avatar": None, "brand_admin": True},
    {"legacy_id": 2, "name": "Bob", "username": "bob", "email": None, "password": None,
     "created_at": "2022-01-02 10:00:00", "steam_id": "7657", "steam_nickname": None, "steam_avatar": None, "brand_admin": False},
]


def ok_batch(request):
    return 200, {"data": [{"index": i, "status": "created", "id": f"id{i}", "reference": it.get("reference")}
                          for i, it in enumerate(request.body["items"])]}


def paged(rows):
    def answer(request):
        start = int(request.query.get("cursor", 0))
        page = rows[start:start + 200]
        nxt = f"https://x/v1/p?cursor={start + 200}" if start + 200 < len(rows) else None
        return 200, {"data": page, "meta": {"count": len(page)}, "links": {"next": nxt}}
    return answer


def account_rows():
    return [{"reference": f"user:{i}", "id": f"U{i}", "username": f"u{i}", "name": "n", "email": "e", "hasPassword": i < 158,
             "steamId": None, "verified": i >= 14, "member": True, "roles": ["platform.brand-admin"] if i < 17 else []}
            for i in range(253)]


def summary(accounts_imported=253):
    return 200, {"data": {"accounts": {"imported": accounts_imported, "withSteam": 143, "placeholders": 14},
                          "messages": {"queuedSince": 0, "suppressedImport": 0}}}


def backfill_ok(request):
    name = request.path.rsplit("/", 1)[1]
    text = {"identity:replay-profiles": "Replayed 254 account profile(s).",
            "identity:announce-social-identities": "Announced 143 linked identity(ies)."}[name]
    return 200, {"data": {"name": name, "output": text}}


def happy_routes(stub):
    stub.route("GET", "operator", (200, {"data": {"smallBusinessScheme": True}}))
    stub.route("POST", "brands/sxlan/roles:sync", (200, {"data": [{"id": "r", "name": "Brand Admin", "defaultKey": "platform.brand-admin"}]}))
    stub.route("POST", "brands/sxlan/imports/accounts", ok_batch)
    stub.route("GET", "brands/sxlan/imports/summary", summary())
    stub.route("GET", "brands/sxlan/imports/accounts", paged(account_rows()))
    stub.route("POST", "brands/sxlan/backfills/identity:replay-profiles", backfill_ok)
    stub.route("POST", "brands/sxlan/backfills/identity:announce-social-identities", backfill_ok)


@pytest.fixture
def work(tmp_path):
    (tmp_path / "work").mkdir()
    (tmp_path / "work" / "users.ndjson").write_text("\n".join(json.dumps(u) for u in USERS) + "\n")
    return tmp_path


def run(stub, work, *args, env=None):
    environment = {**os.environ, "KONVENTIX_API_URL": stub.url, "KONVENTIX_API_TOKEN": TOKEN, "PYTHON": sys.executable,
                   "PATH": os.environ["PATH"]}
    environment.update(env or {})
    return subprocess.run(["bash", str(SCRIPT), "--work", str(work), *args], capture_output=True, text=True,
                          env=environment, timeout=120)


def test_script_is_bash_with_strict_mode_and_syntax_is_valid():
    text = SCRIPT.read_text()
    assert text.startswith("#!/usr/bin/env bash\n")
    assert "\nset -euo pipefail\n" in text
    assert subprocess.run(["bash", "-n", str(SCRIPT)]).returncode == 0
    if shutil.which("shellcheck"):
        assert subprocess.run(["shellcheck", str(SCRIPT)]).returncode == 0


def test_steps_2_to_4_pass_with_every_check_line(stub, work):
    happy_routes(stub)
    result = run(stub, work, "--from", "2", "--to", "4")
    assert result.returncode == 0, result.stdout + result.stderr
    assert "ok   operator smallBusinessScheme = true" in result.stdout
    assert "ok   brand admins = 17" in result.stdout
    posts = stub.calls("POST", "brands/sxlan/imports/accounts")
    assert [p.query.get("dryRun") for p in posts] == ["true", None]  # dry run first, then real
    assert "idempotency-key" not in posts[0].headers and posts[1].headers["idempotency-key"]
    assert all(p.query["source"] == "eventula" for p in posts)
    assert [a["reference"] for a in posts[1].body["items"]] == ["user:1", "user:2"]
    assert (work / "state" / "accounts-imported-at").read_text().endswith("Z")
    assert TOKEN not in result.stdout + result.stderr


def test_an_operator_without_the_small_business_scheme_stops_step_2(stub, work):
    happy_routes(stub)
    stub.route("GET", "operator", (200, {"data": {"smallBusinessScheme": False}}))
    result = run(stub, work, "--from", "2", "--to", "4")
    assert result.returncode != 0
    assert "operator smallBusinessScheme" in result.stderr and "expected 'true', got 'false'" in result.stderr
    assert stub.calls("POST", "brands/sxlan/roles:sync") == []


def test_a_non_2xx_stops_the_run_and_nothing_after_it_is_called(stub, work):
    happy_routes(stub)
    stub.route("POST", "brands/sxlan/roles:sync", (403, {"type": "t", "title": "Forbidden", "status": 403, "code": "forbidden", "detail": "no role"}))
    result = run(stub, work, "--from", "2", "--to", "4")
    assert result.returncode != 0
    assert "forbidden" in result.stderr
    assert stub.calls("POST", "brands/sxlan/imports/accounts") == []


def test_a_failed_item_on_the_real_import_stops_before_the_checks_and_backfills(stub, work):
    happy_routes(stub)

    def fail_on_real(request):
        if request.query.get("dryRun") == "true":
            return ok_batch(request)
        return 200, {"data": [{"index": 0, "status": "created", "id": "a", "reference": "user:1"},
                              {"index": 1, "status": "failed", "reference": "user:2",
                               "problem": {"status": 422, "code": "validation_failed", "detail": "username taken"}}]}

    stub.route("POST", "brands/sxlan/imports/accounts", fail_on_real)
    result = run(stub, work, "--from", "2", "--to", "4")
    assert result.returncode != 0
    assert "user:2" in result.stderr and "username taken" in result.stderr
    assert len(stub.calls("GET", "brands/sxlan/imports/summary")) == 1  # the baseline only, no check
    assert stub.calls("POST", "brands/sxlan/backfills/identity:replay-profiles") == []


def test_a_check_line_mismatch_stops_before_the_backfills(stub, work):
    happy_routes(stub)
    stub.route("GET", "brands/sxlan/imports/summary", summary(accounts_imported=252))
    result = run(stub, work, "--from", "2", "--to", "4")
    assert result.returncode != 0
    assert "FAIL data.accounts.imported" in result.stdout
    assert "check 'accounts summary' failed" in result.stderr
    assert stub.calls("POST", "brands/sxlan/backfills/identity:replay-profiles") == []


def test_an_expect_file_overrides_a_reference_value(stub, work, tmp_path):
    happy_routes(stub)
    expect = tmp_path / "dump.env"
    expect.write_text("# a newer dump\n\nEXPECT_ADMINS=16\nEXPECT_GROSS='13299.30'\n")
    result = run(stub, work, "--from", "2", "--to", "4", "--expect", str(expect))
    assert f"reference values from {expect}" in result.stdout
    assert result.returncode != 0
    assert "check 'brand admins': expected '16', got '17'" in result.stderr


def test_an_expect_file_with_an_unknown_name_stops_before_any_call(stub, work, tmp_path):
    happy_routes(stub)
    expect = tmp_path / "dump.env"
    expect.write_text("EXPECT_ORDER=454\n")
    result = run(stub, work, "--from", "2", "--to", "4", "--expect", str(expect))
    assert result.returncode != 0
    assert "unknown name EXPECT_ORDER" in result.stderr
    assert stub.calls("GET", "operator") == []


def test_the_shipped_expect_files_name_only_known_values(stub, work):
    happy_routes(stub)
    for expect in sorted((SCRIPT.parent / "expect").glob("*.env")):
        result = run(stub, work, "--from", "2", "--to", "2", "--expect", str(expect))
        assert result.returncode == 0, f"{expect.name}: {result.stderr}"


def test_a_backfill_that_reports_another_count_stops_the_run(stub, work):
    happy_routes(stub)
    stub.route("POST", "brands/sxlan/backfills/identity:replay-profiles", (200, {"data": {"name": "x", "output": "Replayed 12 account profile(s)."}}))
    result = run(stub, work, "--from", "2", "--to", "4")
    assert result.returncode != 0
    assert "expected at least 253, got 12" in result.stderr
    assert stub.calls("POST", "brands/sxlan/backfills/identity:announce-social-identities") == []


def test_dry_run_sends_only_dry_calls_and_skips_what_cannot_run_dry(stub, work):
    happy_routes(stub)
    result = run(stub, work, "--dry-run", "--from", "2", "--to", "4")
    assert result.returncode == 0, result.stdout + result.stderr
    assert "skipped in dry run: roles:sync" in result.stdout
    assert stub.calls("POST", "brands/sxlan/roles:sync") == []
    assert stub.calls("POST", "brands/sxlan/backfills/identity:replay-profiles") == []
    posts = stub.calls("POST", "brands/sxlan/imports/accounts")
    assert len(posts) == 1 and posts[0].query["dryRun"] == "true"
    assert not (work / "state" / "accounts-imported-at").exists()
    assert not any(r.method in ("PUT", "DELETE") for r in stub.requests)


def test_step_7_refuses_to_publish_without_the_review_flag(stub, work):
    happy_routes(stub)
    result = run(stub, work, "--from", "7", "--to", "7")
    assert result.returncode != 0
    assert "--texts-reviewed" in result.stderr
    assert not any(r.method in ("POST", "PUT") for r in stub.requests)


def test_dry_step_5_skips_events_the_target_does_not_have_yet(stub, work):
    event = {"legacy_id": 9, "name": "SX31", "slug": "sx31", "starts_at": "2026-11-06 18:00:00", "ends_at": "2026-11-08 12:00:00",
             "description": None, "state": "published", "types": [{"legacy_id": 55, "name": "Standard", "admission": True, "unit_amount_net": "45.00",
             "sales_start": None, "sales_end": None, "max_per_registration": None}],
             "venue": {"legacy_id": 1, "name": "Mensa", "slug": "mensa-hochschule-stralsund", "address_line1": "Zur Schwedenschanze 15",
                       "address_line2": None, "postal_code": "18435", "city": "Stralsund", "country_code": "DE"}}
    (work / "work" / "events.ndjson").write_text(json.dumps(event) + "\n")
    stub.route("POST", "brands/sxlan/venues", (201, {"data": {"id": "V", "slug": "mensa-hochschule-stralsund", "name": "Mensa"}}))
    stub.route("POST", "brands/sxlan/imports/events", ok_batch)
    stub.route("GET", "brands/sxlan/events", paged([]))
    result = run(stub, work, "--dry-run", "--from", "5", "--to", "5")
    assert result.returncode == 0, result.stdout + result.stderr
    assert "skipped in dry run: event sx31 does not exist yet" in result.stdout
    assert [r.query.get("dryRun") for r in stub.requests if r.method == "POST"] == ["true", "true"]
    assert not any(r.method == "PUT" for r in stub.requests)


# -- step 10: the consent gate ---------------------------------------------------------------------

def consent_work(work, buyers=0):
    (work / "state").mkdir(exist_ok=True)
    (work / "state" / "accounts-imported-at").write_text("2026-10-01T10:00:00Z")
    (work / "state" / "version-terms").write_text("VTERMS")
    (work / "state" / "version-registration-terms").write_text("VREG")
    (work / "payload").mkdir(exist_ok=True)
    (work / "payload" / "buyers.json").write_text(json.dumps([f"user:{i}" for i in range(buyers)]))


def consent_routes(stub):
    def grant(request):
        # 254 = the 253 imported accounts + the operator admin who was a member before the import
        return 200, {"data": {"members": 254, "granted": 254, "skipped": 0}}

    stub.route("GET", "brands/sxlan/imports/summary", summary())
    stub.route("POST", "brands/sxlan/consents:grant-imported", grant)
    stub.route("POST", "policies/slug:registration-terms/versions/VREG:publish", (200, {"data": {"state": "published"}}))
    stub.route("POST", "policies/slug:terms/versions/VTERMS:publish", (200, {"data": {"state": "published"}}))
    stub.route("POST", "brands/sxlan/imports/consents", ok_batch)
    stub.route("GET", "brands/sxlan/consents/summary", (200, {"data": [{"policy": "terms", "version": "1.0", "captureContext": "eventula", "count": 201}]}))


def no_glab_env(tmp_path):
    """A PATH with bash and python but without glab, so the gate cannot be read from GitLab."""
    bin_dir = tmp_path / "bin"
    bin_dir.mkdir()
    for tool in ("bash", "python3", "cat", "grep", "date", "sed", "mkdir", "dirname", "basename", "printf", "rm", "mktemp", "env", "head", "mv", "cp"):
        found = shutil.which(tool)
        if found:
            (bin_dir / tool).symlink_to(found)
    return {"PATH": str(bin_dir)}


def test_registration_terms_are_granted_but_the_purchase_agb_stays_draft_while_380_is_open(stub, work, tmp_path):
    consent_work(work)
    consent_routes(stub)
    result = run(stub, work, "--from", "10", "--to", "10", env=no_glab_env(tmp_path))
    assert result.returncode == 0, result.stdout + result.stderr
    grants = stub.calls("POST", "brands/sxlan/consents:grant-imported")
    assert [g.query.get("dryRun") for g in grants] == ["true", None]
    assert grants[1].body == {"grantedAt": "2026-10-01T10:00:00Z", "joinedBy": "2026-10-01T10:00:00Z", "dryRun": False}
    assert stub.calls("POST", "policies/slug:terms/versions/VTERMS:publish") == []
    assert stub.calls("POST", "brands/sxlan/imports/consents") == []
    assert "#380 is still open" in result.stderr and "ALL accounts" in result.stderr
    # registration-terms is published immediately before its consents, and the pending mark is gone again
    order = [r.path for r in stub.requests if r.method == "POST"]
    assert order.index("policies/slug:registration-terms/versions/VREG:publish") < order.index("brands/sxlan/consents:grant-imported")
    assert not list((work / "state").glob("consent-pending-*"))


def test_with_380_fixed_terms_is_published_and_the_buyers_consents_follow(stub, work):
    consent_work(work, buyers=201)
    consent_routes(stub)
    result = run(stub, work, "--from", "10", "--to", "10", "--consent-gate-fixed")
    assert result.returncode == 0, result.stdout + result.stderr
    publish = stub.calls("POST", "policies/slug:terms/versions/VTERMS:publish")[0]
    assert publish.body == {"effectiveAt": "2026-10-01T10:00:00Z"} and publish.query["brand"] == "sxlan"
    real = [c for c in stub.calls("POST", "brands/sxlan/imports/consents") if c.query.get("dryRun") is None][0]
    assert real.body["items"][0]["policy"] == "terms" and len(real.body["items"][0]["accounts"]) == 201
    # the publish comes before the consent import
    order = [r.path for r in stub.requests if r.method == "POST"]
    assert order.index("policies/slug:terms/versions/VTERMS:publish") < order.index("brands/sxlan/imports/consents")


def test_another_number_of_buyers_than_201_stops_before_anything_is_published(stub, work):
    consent_work(work, buyers=200)
    consent_routes(stub)
    result = run(stub, work, "--from", "10", "--to", "10", "--consent-gate-fixed")
    assert result.returncode != 0
    assert "expected '201', got '200'" in result.stderr
    assert stub.calls("POST", "policies/slug:terms/versions/VTERMS:publish") == []


def test_a_second_required_version_makes_grant_imported_stop(stub, work, tmp_path):
    """grant-imported grants every required version in force: 506 would mean `terms` is already effective."""
    consent_work(work)
    consent_routes(stub)
    stub.route("POST", "brands/sxlan/consents:grant-imported", (200, {"data": {"members": 253, "granted": 506, "skipped": 0}}))
    result = run(stub, work, "--from", "10", "--to", "10", env=no_glab_env(tmp_path))
    assert result.returncode != 0
    assert "exactly one required version" in result.stderr
    assert [g.query.get("dryRun") for g in stub.calls("POST", "brands/sxlan/consents:grant-imported")] == ["true"]


# -- step 7: legal texts ------------------------------------------------------------------------------

SLUGS = ["registration-terms", "terms", "privacy", "imprint", "withdrawal"]


def texts_work(work):
    (work / "state").mkdir(exist_ok=True)
    (work / "state" / "accounts-imported-at").write_text("2026-10-01T10:00:00Z")
    texts = work / "texts"
    texts.mkdir(exist_ok=True)
    for slug in SLUGS:
        (texts / f"{slug}.md").write_text(f"# {slug}\n\nText with \"quotes\" and ümläute.\n")


def policy_routes(stub, policies_exist=True):
    stub.route("GET", "brands/sxlan/imports/summary", summary())
    stub.route("POST", "policies", (201, {"data": {"id": "P", "slug": "x", "name": "x", "brand": "sxlan"}}))

    def versions(request):
        slug = request.path.split("/")[1].removeprefix("slug:")
        if request.path.endswith("/versions"):
            if not policies_exist:
                return 404, {"type": "t", "title": "Not Found", "status": 404, "code": "not_found"}
            return 201, {"data": {"id": f"V-{slug}", "policyId": "P", "version": "1.0", "state": "draft"}}
        if request.path.endswith(":publish"):
            return 200, {"data": {"id": f"V-{slug}", "state": "published"}}
        return None

    stub.fallback = lambda request: versions(request) if request.path.startswith("policies/slug:") else None


def test_step_7_publishes_only_texts_without_consent(stub, work):
    texts_work(work)
    policy_routes(stub)
    result = run(stub, work, "--from", "7", "--to", "7", "--texts-reviewed")
    assert result.returncode == 0, result.stdout + result.stderr

    drafts = {r.path.split("/")[1].removeprefix("slug:"): r for r in stub.requests if r.path.endswith("/versions") and r.query.get("dryRun") is None}
    assert set(drafts) == set(SLUGS)
    assert drafts["registration-terms"].body["requiresConsent"] is True and drafts["registration-terms"].body["lawfulBasis"] == "contract"
    assert drafts["terms"].body["requiresConsent"] is True
    assert drafts["privacy"].body["requiresConsent"] is False and drafts["imprint"].body["requiresConsent"] is False
    assert drafts["registration-terms"].body["contentMarkdown"].startswith("# registration-terms")
    assert drafts["registration-terms"].body["reference"] == "eventula:registration-terms:1.0"
    assert drafts["registration-terms"].query["brand"] == "sxlan"

    published = {r.path.split("/")[1].removeprefix("slug:") for r in stub.requests if r.path.endswith(":publish")}
    # Only the texts without consent: the two requires-consent texts are published in step 10, next to their consents.
    assert published == {"privacy", "imprint", "withdrawal"}
    assert all(r.body == {"effectiveAt": "2026-10-01T10:00:00Z"} for r in stub.requests if r.path.endswith(":publish"))
    assert not list((work / "state").glob("consent-pending-*"))


def test_a_dry_step_7_skips_versions_of_policies_that_do_not_exist_yet(stub, work):
    texts_work(work)
    policy_routes(stub, policies_exist=False)
    result = run(stub, work, "--dry-run", "--from", "7", "--to", "7")
    assert result.returncode == 0, result.stdout + result.stderr
    assert "skipped in dry run: version draft of 'terms'" in result.stdout
    assert not any(r.path.endswith(":publish") for r in stub.requests)
    assert all(r.query.get("dryRun") == "true" for r in stub.requests)


def test_a_missing_text_file_stops_step_7(stub, work):
    texts_work(work)
    (work / "texts" / "imprint.md").unlink()
    policy_routes(stub)
    result = run(stub, work, "--from", "7", "--to", "7", "--texts-reviewed")
    assert result.returncode != 0 and "imprint.md" in result.stderr
    assert not any(r.path.endswith(":publish") for r in stub.requests)


# -- step 8: dependent imports ----------------------------------------------------------------------

def test_a_dry_step_8_on_an_empty_target_skips_instead_of_failing(stub, work):
    (work / "work" / "events.ndjson").write_text("")
    stub.route("GET", "brands/sxlan/imports/accounts", paged([]))
    result = run(stub, work, "--dry-run", "--from", "8", "--to", "8")
    assert result.returncode == 0, result.stdout + result.stderr
    assert "skipped in dry run: accounts on the target" in result.stdout
    assert not any(r.method == "POST" for r in stub.requests)


def test_a_real_step_8_without_its_prerequisites_is_a_hard_stop(stub, work):
    (work / "work" / "events.ndjson").write_text("")
    stub.route("GET", "brands/sxlan/imports/summary", summary())
    stub.route("GET", "brands/sxlan/imports/accounts", paged(account_rows()[:10]))
    result = run(stub, work, "--from", "8", "--to", "8")
    assert result.returncode != 0
    assert "accounts on the target: the target has '10', expected 253" in result.stderr
    assert not any(r.method == "POST" for r in stub.requests)


def test_a_254_member_target_passes_because_members_are_brand_wide(stub, work, tmp_path):
    consent_work(work)
    consent_routes(stub)
    result = run(stub, work, "--from", "10", "--to", "10", env=no_glab_env(tmp_path))
    assert result.returncode == 0, result.stdout + result.stderr
    assert "members covered by grant-imported = 254" in result.stdout


def test_a_member_count_below_the_imported_accounts_stops(stub, work, tmp_path):
    consent_work(work)
    consent_routes(stub)
    stub.route("POST", "brands/sxlan/consents:grant-imported", (200, {"data": {"members": 200, "granted": 200, "skipped": 0}}))
    result = run(stub, work, "--from", "10", "--to", "10", env=no_glab_env(tmp_path))
    assert result.returncode != 0
    assert "expected at least 253, got 200" in result.stderr
    assert [g.query.get("dryRun") for g in stub.calls("POST", "brands/sxlan/consents:grant-imported")] == ["true"]


def test_a_stop_after_the_publish_leaves_a_persistent_pending_mark_and_warns(stub, work, tmp_path):
    consent_work(work)
    consent_routes(stub)
    stub.route("POST", "brands/sxlan/consents:grant-imported", (200, {"data": {"members": 254, "granted": 508, "skipped": 0}}))
    result = run(stub, work, "--from", "10", "--to", "10", env=no_glab_env(tmp_path))
    assert result.returncode != 0
    assert (work / "state" / "consent-pending-registration-terms").exists()
    assert "A REQUIRED TEXT IS PUBLISHED BUT ITS CONSENTS ARE NOT WRITTEN: registration-terms" in result.stderr
    # a later run of another step still warns while the mark stands
    again = run(stub, work, "--from", "2", "--to", "2")
    assert "registration-terms" in again.stderr and "A REQUIRED TEXT IS PUBLISHED" in again.stderr


# -- the run-start baseline ------------------------------------------------------------------------

def sales_summary(confirmed, paid, none, admissions, unplaced, consumed, orders=449):
    return 200, {"data": {
        "registrations": {"byStatus": {"confirmed": confirmed}, "byPaymentStatus": {"paid": paid, "none": none},
                          "quotas": [{"name": "Sitzplätze", "consumed": consumed}]},
        "orders": {"count": orders, "gross": "13167.30", "invoices": 0}, "messages": {"queuedSince": 0},
        "admissions": {"issued": admissions}, "resources": {"claims": {"unplaced": unplaced}}}}


FAKE_EXTRACT = """#!/usr/bin/env python3
import json, os, sys
users = {}
for line in open(os.path.join(os.environ["MAP_DIR"], "users.tsv")):
    f = line.rstrip("\\n").split("\\t")
    users[f[0]] = f[1]
ticket = {"ticket_id": 1, "event": "E1", "holder": users["1"], "type": "T", "type_key": "1", "unit_amount": "45.00"}
print(json.dumps({"kind": "order", "purchase_id": 1, "buyer": users["2"], "at": "2025-10-31 09:12:00", "provider": "paypal",
                  "transaction_id": "X", "tickets": [ticket]}))
print("449 Bestellungen mit 454 Tickets, 32 Tickets ohne Bestellung; ausgelassen: 1 Abendkasse unbezahlt, 60 widerrufen", file=sys.stderr)
print("je Event: 2=104, 3=53, 4=110, 6=114, 7=81, 9=24", file=sys.stderr)
"""


def step_8_setup(stub, work, tmp_path, after):
    """Step 8 end to end against the stub: a docker stand-in, a fake sales extract, a target already holding 10 of everything."""
    home = tmp_path / "home"
    shutil.copytree(SCRIPT.parent, home, ignore=shutil.ignore_patterns("tests", "__pycache__", ".pytest_cache"))
    (home / "extract-sales.py").write_text(FAKE_EXTRACT)
    bin_dir = tmp_path / "fakebin"
    bin_dir.mkdir()
    docker = bin_dir / "docker"
    docker.write_text("#!/usr/bin/env bash\necho true\n")
    docker.chmod(0o755)

    event = {"legacy_id": 9, "slug": "sx31", "types": [{"legacy_id": i, "name": f"T{i}"} for i in range(1, 65)]}
    (work / "work" / "events.ndjson").write_text(json.dumps(event) + "\n")
    (work / "payload").mkdir(exist_ok=True)
    (work / "payload" / "event-slugs.tsv").write_text("9\tsx31\n")
    (work / "mysql-root-pw").write_text("pw")

    stub.route("GET", "brands/sxlan/imports/accounts", paged(account_rows()))
    stub.route("GET", "brands/sxlan/events", paged([{"id": "E1", "slug": "sx31"}]))
    stub.route("GET", "brands/sxlan/events/E1/registration-types",
               paged([{"id": f"TY{i}", "reference": f"type:{i}", "name": f"T{i}"} for i in range(1, 65)]))
    stub.route("GET", "brands/sxlan/imports/registrations", paged([{"reference": f"ticket:{i}"} for i in range(486)]))
    stub.route("POST", "brands/sxlan/imports/registrations", ok_batch)
    stub.route("POST", "brands/sxlan/imports/orders", ok_batch)
    answers = iter([sales_summary(10, 10, 10, 10, 10, 10)])  # the baseline: the target already holds 10 of each

    def summary_route(request):
        return next(answers, None) or after

    stub.route("GET", "brands/sxlan/imports/summary", summary_route)
    return {"PATH": f"{bin_dir}:{os.environ['PATH']}"}, home


def run_home(stub, work, home, env, *args):
    environment = {**os.environ, "KONVENTIX_API_URL": stub.url, "KONVENTIX_API_TOKEN": TOKEN, "PYTHON": sys.executable, **env}
    return subprocess.run(["bash", str(home / "run-migration.sh"), "--work", str(work), *args], capture_output=True, text=True,
                          env=environment, timeout=120)


def test_step_8_passes_on_a_target_that_already_holds_registrations_and_admissions(stub, work, tmp_path):
    env, home = step_8_setup(stub, work, tmp_path, sales_summary(496, 464, 42, 436, 34, 34))
    result = run_home(stub, work, home, env, "--from", "8", "--to", "8")
    assert result.returncode == 0, result.stdout + result.stderr
    assert "ok   data.registrations.byStatus.confirmed (baseline 10): '496'" in result.stdout
    assert "data.admissions.issued (baseline 10): '436'" in result.stdout


def test_step_8_with_a_wrong_delta_stops(stub, work, tmp_path):
    env, home = step_8_setup(stub, work, tmp_path, sales_summary(495, 464, 42, 436, 34, 34))
    result = run_home(stub, work, home, env, "--from", "8", "--to", "8")
    assert result.returncode != 0
    assert "FAIL data.registrations.byStatus.confirmed (baseline 10)" in result.stdout
    assert "check 'sales summary' failed" in result.stderr


def test_a_rerun_of_step_10_does_not_publish_an_already_published_text_again(stub, work, tmp_path):
    consent_work(work)
    (work / "state" / "published-registration-terms").write_text("2026-10-01T10:00:00Z")
    consent_routes(stub)
    result = run(stub, work, "--from", "10", "--to", "10", env=no_glab_env(tmp_path))
    assert result.returncode == 0, result.stdout + result.stderr
    assert "registration-terms: already published by an earlier run" in result.stdout
    assert stub.calls("POST", "policies/slug:registration-terms/versions/VREG:publish") == []


def test_a_refused_publish_clears_the_pending_mark_because_nothing_went_live(stub, work, tmp_path):
    consent_work(work)
    consent_routes(stub)
    stub.route("POST", "policies/slug:registration-terms/versions/VREG:publish",
               (409, {"type": "t", "title": "Conflict", "status": 409, "code": "http_409", "detail": "superseded"}))
    result = run(stub, work, "--from", "10", "--to", "10", env=no_glab_env(tmp_path))
    assert result.returncode != 0
    assert "was refused" in result.stderr
    assert not list((work / "state").glob("consent-pending-*"))
    assert "A REQUIRED TEXT IS PUBLISHED" not in result.stderr


def test_a_5xx_while_publishing_keeps_the_pending_mark(stub, work, tmp_path):
    consent_work(work)
    consent_routes(stub)
    stub.route("POST", "policies/slug:registration-terms/versions/VREG:publish",
               (503, {"type": "t", "title": "Unavailable", "status": 503, "code": "http_503", "detail": "later"}))
    result = run(stub, work, "--from", "10", "--to", "10", env=no_glab_env(tmp_path))
    assert result.returncode != 0
    assert "no definite answer" in result.stderr
    assert (work / "state" / "consent-pending-registration-terms").exists()


def test_a_publish_whose_answer_never_arrives_keeps_the_pending_mark(stub, work, tmp_path):
    consent_work(work)
    consent_routes(stub)
    # 200 but not the published state: the call may have taken effect, so it is not a refusal.
    stub.route("POST", "policies/slug:registration-terms/versions/VREG:publish", (200, {"data": {"state": "draft"}}))
    result = run(stub, work, "--from", "10", "--to", "10", env=no_glab_env(tmp_path))
    assert result.returncode != 0
    assert (work / "state" / "consent-pending-registration-terms").exists()


# -- baseline lifecycle (wrapper level) ---------------------------------------------------------------

def test_a_dry_pass_writes_neither_baseline_nor_run_start(stub, work):
    happy_routes(stub)
    result = run(stub, work, "--dry-run", "--from", "2", "--to", "4")
    assert result.returncode == 0, result.stdout + result.stderr
    assert not (work / "state" / "baseline.json").exists()
    assert not (work / "state" / "run-start").exists()


def test_from_8_with_a_run_start_but_no_baseline_stops(stub, work):
    happy_routes(stub)
    (work / "state").mkdir(exist_ok=True)
    (work / "state" / "run-start").write_text("2026-09-22T10:00:00Z\n")
    result = run(stub, work, "--from", "8", "--to", "8")
    assert result.returncode != 0
    assert "no state/baseline.json" in result.stderr
    assert stub.requests == []


def test_a_baseline_file_is_used_and_copied(stub, work, tmp_path):
    happy_routes(stub)
    given = tmp_path / "pre-run.json"
    given.write_text(json.dumps(summary(0)[1]))
    (work / "state").mkdir(exist_ok=True)
    (work / "state" / "run-start").write_text("2026-09-22T10:00:00Z\n")
    result = run(stub, work, "--from", "2", "--to", "2", "--baseline-file", str(given))
    assert result.returncode == 0, result.stdout + result.stderr
    assert json.loads((work / "state" / "baseline.json").read_text()) == summary(0)[1]
    assert stub.calls("GET", "brands/sxlan/imports/summary") == []  # not taken from the server


def test_accept_no_baseline_runs_without_one(stub, work):
    happy_routes(stub)
    (work / "state").mkdir(exist_ok=True)
    (work / "state" / "run-start").write_text("2026-09-22T10:00:00Z\n")
    result = run(stub, work, "--from", "2", "--to", "2", "--accept-no-baseline")
    assert result.returncode == 0, result.stdout + result.stderr
    assert "--accept-no-baseline" in result.stdout
    assert not (work / "state" / "baseline.json").exists()


# -- step 12: help (FAQ) ------------------------------------------------------------------------------

PNG_BYTES = b"\x89PNG\r\n\x1a\n" + b"x" * 20


def help_work(work):
    """2 categories, 25 entries; entries 14-18 carry one image each (5 images), as in the production dump."""
    (work / "work").mkdir(exist_ok=True)
    (work / "state").mkdir(exist_ok=True)
    lines = [
        {"kind": "category", "legacy_id": 1, "name": "FAQ", "slug": "faq", "description": "", "status": "PUBLISHED", "position": 0},
        {"kind": "category", "legacy_id": 2, "name": "Eure Fragen", "slug": "eure-fragen", "description": "", "status": "PUBLISHED", "position": 1},
    ]
    help_dir = work / "help"
    (help_dir / "images").mkdir(parents=True, exist_ok=True)
    for i in range(1, 26):
        category = 1 if i <= 13 else 2
        images = []
        text = f"Antwort {i}\n"
        if 14 <= i <= 18:
            (help_dir / "images" / str(i)).mkdir(exist_ok=True)
            (help_dir / "images" / str(i) / "plan.png").write_bytes(PNG_BYTES)
            images = [{"name": "plan.png", "file": f"images/{i}/plan.png", "alt": ""}]
            text += "\n![](image:plan.png)\n"
        lines.append({"legacy_id": i, "category_id": category, "category_slug": "faq" if category == 1 else "eure-fragen",
                      "category_status": "PUBLISHED", "display_name": f"Frage {i}?", "nice_name": f"frage-{i}",
                      "position": i, "images": images})
        (help_dir / f"{i}.md").write_text(text)
    (work / "work" / "help.ndjson").write_text("\n".join(json.dumps(line) for line in lines) + "\n")
    return lines


def help_routes(stub, categories=2, entries=25, console_made=0):
    """console_made: FAQ rows without an eventula: reference, added by hand in the console (entries and categories)."""
    def entry_rows(request):
        rows = [{"id": f"E{i}", "reference": f"eventula:help-entry:{i}",
                 "categoryReference": f"eventula:help-category:{1 if i <= 13 else 2}", "slug": f"frage-{i}",
                 "answer": "x\n\n![](media:01HZZZZZZZZZZZZZZZZZZZZZZZ)" if 14 <= i <= 18 else "x", "published": True}
                for i in range(1, entries + 1)]
        rows += [{"id": f"EC{i}", "reference": None, "categoryReference": None, "slug": f"hand-{i}", "answer": "x", "published": True}
                 for i in range(console_made)]
        return paged(rows)(request)

    def category_rows(request):
        rows = [{"id": f"C{i}", "reference": f"eventula:help-category:{i}", "title": "t", "slug": "faq" if i == 1 else "eure-fragen",
                 "published": True} for i in range(1, categories + 1)]
        rows += [{"id": f"CC{i}", "reference": None, "title": "t", "slug": f"hand-{i}", "published": True} for i in range(console_made)]
        return paged(rows)(request)

    stub.route("GET", "brands/sxlan/faq/categories", category_rows)
    stub.route("GET", "brands/sxlan/faq/entries", entry_rows)
    stub.route("POST", "brands/sxlan/faq/categories", (201, {"data": {"id": "C"}}))
    stub.route("POST", "brands/sxlan/faq/entries", (201, {"data": {"id": "E", "images": {}}}))


def test_step_help_refuses_a_real_run_without_the_review_flag(stub, work):
    help_work(work)
    help_routes(stub)
    result = run(stub, work, "--step", "help")
    assert result.returncode != 0
    assert "STOP:" in result.stderr and "--help-reviewed" in result.stderr
    assert not any(r.method in ("POST", "PUT") for r in stub.requests)


def test_a_dry_step_help_posts_dry_only_and_skips_entries_without_categories(stub, work):
    help_work(work)
    help_routes(stub, categories=0)
    result = run(stub, work, "--dry-run", "--step", "help")
    assert result.returncode == 0, result.stdout + result.stderr
    posts = [r for r in stub.requests if r.method == "POST"]
    assert [r.path for r in posts] == ["brands/sxlan/faq/categories"] * 2
    assert all(r.query.get("dryRun") == "true" for r in posts)
    assert "skipped in dry run: 25 entry dry run(s)" in result.stdout


def test_a_dry_step_help_posts_every_entry_when_the_categories_exist(stub, work):
    help_work(work)
    help_routes(stub)
    result = run(stub, work, "--dry-run", "--step", "help")
    assert result.returncode == 0, result.stdout + result.stderr
    posts = [r for r in stub.requests if r.method == "POST"]
    assert len(posts) == 27 and all(r.query.get("dryRun") == "true" for r in posts)
    assert not any(r.method in ("PUT", "DELETE") for r in stub.requests)


def test_a_reviewed_step_help_posts_categories_before_entries_each_dry_then_real(stub, work):
    help_work(work)
    (work / "help" / "3.md").write_text("Von Hand verbessert.\n")
    help_routes(stub)
    result = run(stub, work, "--step", "help", "--help-reviewed")
    assert result.returncode == 0, result.stdout + result.stderr
    assert "ok   faq categories = 2" in result.stdout and "ok   faq entries = 25" in result.stdout

    posts = [r for r in stub.requests if r.method == "POST"]
    assert [r.path.rsplit("/", 1)[1] for r in posts] == ["categories"] * 4 + ["entries"] * 50
    real_entries = [r for r in posts if r.path.endswith("entries") and r.query.get("dryRun") is None]
    assert len(real_entries) == 25
    assert [r.query.get("dryRun") for r in posts[:4]] == ["true", None, "true", None]
    by_reference = {r.body["reference"]: r.body for r in real_entries}
    assert by_reference["eventula:help-entry:3"]["answer"] == "Von Hand verbessert."
    assert by_reference["eventula:help-entry:3"]["categoryReference"] == "eventula:help-category:1"
    image = by_reference["eventula:help-entry:14"]["images"][0]
    assert image["name"] == "plan.png" and image["contentBase64"] == base64.b64encode(PNG_BYTES).decode()
    assert "![](image:plan.png)" in by_reference["eventula:help-entry:14"]["answer"]


def test_a_wrong_entry_count_stops_step_help(stub, work):
    help_work(work)
    help_routes(stub, entries=24)
    result = run(stub, work, "--step", "help", "--help-reviewed")
    assert result.returncode != 0
    assert "faq entries" in result.stderr and "expected '25', got '24'" in result.stderr


def test_a_missing_reviewed_markdown_file_stops_step_help(stub, work):
    help_work(work)
    (work / "help" / "7.md").unlink()
    help_routes(stub)
    result = run(stub, work, "--step", "help", "--help-reviewed")
    assert result.returncode != 0 and "7.md" in result.stderr
    assert not any(r.method == "POST" for r in stub.requests)


def test_console_made_faq_rows_do_not_break_the_step_help_counts(stub, work):
    help_work(work)
    help_routes(stub, console_made=2)
    result = run(stub, work, "--step", "help", "--help-reviewed")
    assert result.returncode == 0, result.stdout + result.stderr
    assert "ok   faq categories = 2" in result.stdout and "ok   faq entries = 25" in result.stdout


def test_a_missing_imported_entry_still_fails_beside_console_made_rows(stub, work):
    help_work(work)
    help_routes(stub, entries=24, console_made=2)
    result = run(stub, work, "--step", "help", "--help-reviewed")
    assert result.returncode != 0
    assert "faq entries" in result.stderr and "expected '25', got '24'" in result.stderr
