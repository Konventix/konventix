import json

import pytest

from api import ApiError, BatchFailed, Client, pick


def client(stub, **kwargs):
    return Client(stub.url, "kvx_" + "s" * 48, sleep=lambda s: None, **kwargs)


def ok_batch(request):
    return 200, {"data": [{"index": i, "status": "created", "id": f"id{i}", "reference": item["reference"]}
                          for i, item in enumerate(request.body["items"])]}


def test_requests_carry_the_bearer_token_and_never_leak_it_in_errors(stub):
    stub.route("GET", "operator", (200, {"data": {"smallBusinessScheme": True}}))
    stub.route("GET", "brands/x", (403, {"type": "t", "title": "Forbidden", "status": 403, "code": "forbidden", "detail": "no"}))
    api = client(stub)
    assert api.get("operator")["data"]["smallBusinessScheme"] is True
    assert stub.requests[0].headers["authorization"] == "Bearer kvx_" + "s" * 48
    with pytest.raises(ApiError) as caught:
        api.get("brands/x")
    assert caught.value.status == 403 and caught.value.code == "forbidden"
    assert "kvx_" not in str(caught.value)


def test_plain_http_is_refused_except_on_loopback():
    with pytest.raises(ValueError, match="https"):
        Client("http://api.example.org/v1", "kvx_x")
    Client("http://127.0.0.1:1/v1", "kvx_x")
    assert Client("https://api.example.org", "kvx_x").base == "https://api.example.org/v1"


def test_a_missing_token_is_an_error_naming_the_variable(monkeypatch):
    monkeypatch.delenv("KONVENTIX_API_TOKEN", raising=False)
    monkeypatch.setenv("KONVENTIX_API_URL", "https://api.example.org")
    with pytest.raises(SystemExit, match="KONVENTIX_API_TOKEN"):
        Client.from_env()


def test_import_sends_batches_of_100_by_default(stub, monkeypatch):
    monkeypatch.delenv("KONVENTIX_BATCH_SIZE", raising=False)
    stub.route("POST", "brands/sxlan/imports/accounts", ok_batch)
    items = [{"reference": f"user:{i}"} for i in range(253)]
    client(stub).import_batches("brands/sxlan/imports/accounts", items, step="accounts")
    assert [len(c.body["items"]) for c in stub.calls("POST", "brands/sxlan/imports/accounts")] == [100, 100, 53]


@pytest.mark.parametrize("value", ["0", "501", "fifty", "-5"])
def test_a_batch_size_outside_1_to_500_is_refused_before_any_call(stub, monkeypatch, value):
    monkeypatch.setenv("KONVENTIX_BATCH_SIZE", value)
    stub.route("POST", "brands/sxlan/imports/accounts", ok_batch)
    with pytest.raises(ValueError, match="KONVENTIX_BATCH_SIZE"):
        client(stub).import_batches("brands/sxlan/imports/accounts", [{"reference": "user:1"}], step="accounts")
    assert stub.calls("POST", "brands/sxlan/imports/accounts") == []


def test_import_splits_into_batches_of_500_with_deterministic_idempotency_keys(stub, monkeypatch):
    monkeypatch.setenv("KONVENTIX_BATCH_SIZE", "500")
    stub.route("POST", "brands/sxlan/imports/accounts", ok_batch)
    items = [{"reference": f"user:{i}"} for i in range(1203)]
    result = client(stub).import_batches("brands/sxlan/imports/accounts", items, step="accounts")
    calls = stub.calls("POST", "brands/sxlan/imports/accounts")
    assert [len(c.body["items"]) for c in calls] == [500, 500, 203]
    assert all(c.query["source"] == "eventula" for c in calls)
    assert result["created"] == 1203 and result["failed"] == 0

    keys = [c.headers["idempotency-key"] for c in calls]
    assert len(set(keys)) == 3 and all(len(k) < 255 for k in keys)
    stub.requests.clear()
    client(stub).import_batches("brands/sxlan/imports/accounts", items, step="accounts")
    assert [c.headers["idempotency-key"] for c in stub.calls("POST", "brands/sxlan/imports/accounts")] == keys

    stub.requests.clear()
    client(stub).import_batches("brands/sxlan/imports/accounts", items, step="accounts", epoch=2)
    assert stub.requests[0].headers["idempotency-key"] != keys[0]


def test_a_changed_payload_changes_the_key(stub):
    stub.route("POST", "p", ok_batch)
    api = client(stub)
    api.import_batches("p", [{"reference": "a"}], step="s")
    api.import_batches("p", [{"reference": "b"}], step="s")
    assert stub.requests[0].headers["idempotency-key"] != stub.requests[1].headers["idempotency-key"]


def test_dry_run_sends_the_flag_no_key_and_requires_the_acknowledgement(stub):
    stub.route("POST", "p", ok_batch)
    client(stub).import_batches("p", [{"reference": "a"}], step="s", dry_run=True)
    request = stub.requests[0]
    assert request.query["dryRun"] == "true" and "idempotency-key" not in request.headers

    # A server that does not acknowledge the dry run might have written for real.
    stub.ack_dry_run = False
    with pytest.raises(ApiError, match="dry run"):
        client(stub).import_batches("p", [{"reference": "a"}], step="s", dry_run=True)


def test_any_failed_item_stops_before_the_next_batch(stub):
    def answer(request):
        data = []
        for i, item in enumerate(request.body["items"]):
            if item["reference"] == "user:7":
                data.append({"index": i, "status": "failed", "reference": "user:7",
                             "problem": {"status": 422, "code": "validation_failed", "detail": "The e-mail is taken."}})
            else:
                data.append({"index": i, "status": "created", "id": "x", "reference": item["reference"]})
        return 200, {"data": data}

    stub.route("POST", "p", answer)
    items = [{"reference": f"user:{i}"} for i in range(600)]
    with pytest.raises(BatchFailed) as caught:
        client(stub).import_batches("p", items, step="accounts")
    assert len(stub.calls("POST", "p")) == 1  # the second batch was never sent
    assert caught.value.failures[0]["reference"] == "user:7"
    assert "validation_failed" in str(caught.value) and "e-mail is taken" in str(caught.value)


def test_non_2xx_on_a_batch_is_a_hard_stop(stub):
    stub.route("POST", "p", (422, {"type": "t", "title": "x", "status": 422, "code": "validation_failed", "detail": "bad"}))
    with pytest.raises(ApiError) as caught:
        client(stub).import_batches("p", [{"reference": "a"}], step="s")
    assert caught.value.status == 422


def test_a_short_answer_is_a_hard_stop(stub):
    stub.route("POST", "p", (200, {"data": []}))
    with pytest.raises(BatchFailed, match="0 results for 1 item"):
        client(stub).import_batches("p", [{"reference": "a"}], step="s")


def test_a_replayed_failure_points_at_the_idempotency_epoch(stub):
    stub.route("POST", "p", (200, {"data": [{"index": 0, "status": "failed", "reference": "a",
                                              "problem": {"status": 422, "code": "validation_failed", "detail": "d"}}]},
                             {"Idempotent-Replayed": "true"}))
    with pytest.raises(BatchFailed, match="replayed"):
        client(stub).import_batches("p", [{"reference": "a"}], step="s")


def test_rate_limit_is_retried_with_the_server_wait(stub):
    state = {"n": 0}

    def answer(request):
        state["n"] += 1
        if state["n"] == 1:
            return 429, {"type": "t", "title": "x", "status": 429, "code": "rate_limited"}, {"Retry-After": "7"}
        return 200, {"data": {"ok": True}}

    stub.route("GET", "operator", answer)
    waits = []
    api = Client(stub.url, "kvx_x", sleep=waits.append)
    assert api.get("operator")["data"]["ok"] is True
    assert waits == [7]


def test_pages_follow_the_cursor_and_find_matches(stub):
    def answer(request):
        if request.query.get("cursor") == "c2":
            return 200, {"data": [{"slug": "c"}], "meta": {"count": 1}, "links": {"next": None}}
        return 200, {"data": [{"slug": "a"}, {"slug": "b"}], "meta": {"count": 2},
                     "links": {"next": "https://api.example.org/v1/brands/sxlan/events?limit=2&cursor=c2"}}

    stub.route("GET", "brands/sxlan/events", answer)
    api = client(stub)
    assert [r["slug"] for r in api.pages("brands/sxlan/events")] == ["a", "b", "c"]
    assert api.find("brands/sxlan/events", "slug", "c") == {"slug": "c"}
    assert api.find("brands/sxlan/events", "slug", "zzz") is None


def test_pick_walks_dotted_paths_and_selectors():
    doc = {"data": {"registrations": {"quotas": [{"name": "Sitzplätze", "consumed": 24}]}, "orders": {"gross": "13167.30"}}}
    assert pick(doc, "data.orders.gross") == "13167.30"
    assert pick(doc, "data.registrations.quotas[name=Sitzplätze].consumed") == 24
    assert pick(doc, "data.nope.deeper") is None


def test_an_empty_import_is_a_hard_stop_not_a_success(stub):
    with pytest.raises(BatchFailed, match="no items"):
        client(stub).import_batches("p", [], step="s")
    assert stub.requests == []


def test_pick_selects_rows_by_several_fields():
    doc = {"data": [{"policy": "terms", "captureContext": "other", "count": 1}, {"policy": "terms", "captureContext": "eventula", "count": 201}]}
    assert pick(doc, "data[policy=terms,captureContext=eventula].count") == 201


def test_an_unexpected_item_status_is_a_clean_stop(stub):
    stub.route("POST", "p", (200, {"data": [{"index": 0, "status": "queued"}]}))
    with pytest.raises(BatchFailed, match="unexpected item status 'queued'"):
        client(stub).import_batches("p", [{"reference": "a"}], step="s")


def test_retry_after_accepts_seconds_and_http_dates():
    from api import retry_after
    assert retry_after("7", 1) == 7
    assert retry_after(None, 3) == 3
    assert retry_after("garbage", 4) == 4
    assert 0 <= retry_after("Wed, 21 Oct 2015 07:28:00 GMT", 9) == 0  # a date in the past waits no time


def test_check_compares_with_baseline_plus_delta(stub, tmp_path, monkeypatch, capsys):
    from api import main
    stub.route("GET", "brands/sxlan/imports/summary", (200, {"data": {"registrations": {"byStatus": {"confirmed": 500}, "quotas": [{"name": "Sitzplätze", "consumed": 24}]}}}))
    baseline = tmp_path / "b.json"
    baseline.write_text(json.dumps({"data": {"registrations": {"byStatus": {"confirmed": 14}, "quotas": []}}}))
    monkeypatch.setenv("KONVENTIX_API_URL", stub.url)
    monkeypatch.setenv("KONVENTIX_API_TOKEN", "kvx_x")
    args = ["check", "--baseline", str(baseline), "brands/sxlan/imports/summary"]
    assert main([*args, "data.registrations.byStatus.confirmed=+486", "data.registrations.quotas[name=Sitzplätze].consumed=+24"]) == 0
    assert main([*args, "data.registrations.byStatus.confirmed=+485"]) == 1


def test_a_non_object_item_is_a_clean_stop(stub):
    stub.route("POST", "p", (200, {"data": ["created"]}))
    with pytest.raises(BatchFailed, match="not an object"):
        client(stub).import_batches("p", [{"reference": "a"}], step="s")


def run_main(stub, monkeypatch, *argv):
    import api

    monkeypatch.setenv("KONVENTIX_API_URL", stub.url)
    monkeypatch.setenv("KONVENTIX_API_TOKEN", "kvx_" + "s" * 48)
    return api.main(list(argv))


def test_a_5xx_is_exit_5_no_definite_answer(stub, monkeypatch, capsys):
    stub.route("POST", "policies/p/publish", (503, {"type": "t", "title": "Unavailable", "status": 503, "code": "http_503", "detail": "later"}))
    assert run_main(stub, monkeypatch, "post", "policies/p/publish") == 5
    assert "kvx_" not in capsys.readouterr().err


@pytest.mark.parametrize("error", [TimeoutError("timed out"), ConnectionResetError("reset"), OSError("boom"),
                                   __import__("http.client").client.IncompleteRead(b"x"), __import__("http.client").client.RemoteDisconnected("gone")])
def test_a_timeout_or_dropped_connection_is_exit_5_without_a_traceback(stub, monkeypatch, capsys, error):
    def explode(*args, **kwargs):
        raise error

    monkeypatch.setattr("urllib.request.urlopen", explode)
    assert run_main(stub, monkeypatch, "post", "policies/p/publish") == 5
    err = capsys.readouterr().err
    assert "Traceback" not in err and "kvx_" not in err and "FEHLER" in err


def test_a_timeout_while_reading_the_answer_is_exit_5(stub, monkeypatch, capsys):
    import urllib.request

    class Broken:
        status = 200
        headers = {}

        def __enter__(self):
            return self

        def __exit__(self, *args):
            return False

        def read(self):
            raise TimeoutError("read timed out")

    monkeypatch.setattr(urllib.request, "urlopen", lambda *a, **k: Broken())
    assert run_main(stub, monkeypatch, "post", "policies/p/publish") == 5
    assert "Traceback" not in capsys.readouterr().err


def test_a_4xx_stays_exit_1_and_a_404_exit_4(stub, monkeypatch):
    stub.route("POST", "a", (409, {"status": 409, "code": "http_409", "detail": "superseded"}))
    assert run_main(stub, monkeypatch, "post", "a") == 1
    assert run_main(stub, monkeypatch, "post", "missing") == 4


def test_where_prefix_operator_matches_only_rows_starting_with_the_prefix():
    from api import matches

    assert matches({"reference": "eventula:help-entry:1"}, "reference^=eventula:help-")
    assert not matches({"reference": None}, "reference^=eventula:help-")
    assert not matches({"reference": "console:eventula:help-"}, "reference^=eventula:help-")
