"""verify-help.py against a stub of the list endpoints."""

import json
import os
import subprocess
import sys
from pathlib import Path

import pytest

SCRIPT = Path(__file__).resolve().parent.parent / "verify-help.py"
TOKEN = "kvx_" + "v" * 48

SOURCE = [
    {"kind": "category", "legacy_id": 1, "name": "FAQ", "slug": "faq", "description": "", "status": "PUBLISHED", "position": 0},
    {"legacy_id": 14, "category_id": 1, "category_slug": "faq", "category_status": "PUBLISHED", "display_name": "Wie komme ich hin?",
     "nice_name": "wie-komme-ich-hin", "position": 0, "images": [{"name": "plan.png", "file": "images/14/plan.png", "alt": ""}]},
    {"legacy_id": 15, "category_id": 1, "category_slug": "faq", "category_status": "PUBLISHED", "display_name": "Was kostet es?",
     "nice_name": "was-kostet-es", "position": 1, "images": []},
]


def categories():
    return [{"id": "C1", "reference": "eventula:help-category:1", "title": "FAQ", "slug": "faq", "published": True}]


def entries():
    return [
        {"id": "E14", "reference": "eventula:help-entry:14", "categoryReference": "eventula:help-category:1",
         "slug": "wie-komme-ich-hin", "answer": "Hier\n\n![](media:01HZZZZZZZZZZZZZZZZZZZZZZZ)", "published": True},
        {"id": "E15", "reference": "eventula:help-entry:15", "categoryReference": "eventula:help-category:1",
         "slug": "was-kostet-es", "answer": "Nichts", "published": True},
    ]


def run(stub, tmp_path, cats, ents):
    ndjson = tmp_path / "help.ndjson"
    ndjson.write_text("\n".join(json.dumps(line) for line in SOURCE) + "\n")
    stub.route("GET", "brands/sxlan/faq/categories", (200, {"data": cats, "links": {"next": None}}))
    stub.route("GET", "brands/sxlan/faq/entries", (200, {"data": ents, "links": {"next": None}}))
    env = {**os.environ, "KONVENTIX_API_URL": stub.url, "KONVENTIX_API_TOKEN": TOKEN}
    return subprocess.run([sys.executable, str(SCRIPT), str(ndjson)], capture_output=True, text=True, env=env, timeout=60)


def test_matching_counts_references_slugs_and_images_pass(stub, tmp_path):
    result = run(stub, tmp_path, categories(), entries())
    assert result.returncode == 0, result.stdout + result.stderr
    assert "  ok   " in result.stdout and "FAIL" not in result.stdout
    assert "1 categories, 2 entries, 1 images" in result.stdout


def test_a_missing_entry_fails(stub, tmp_path):
    result = run(stub, tmp_path, categories(), entries()[:1])
    assert result.returncode == 1
    assert "FAIL" in result.stdout and "eventula:help-entry:15" in result.stdout


def test_a_different_slug_fails(stub, tmp_path):
    ents = entries()
    ents[1]["slug"] = "was-kostet-es-2"
    result = run(stub, tmp_path, categories(), ents)
    assert result.returncode == 1 and "FAIL" in result.stdout and "was-kostet-es-2" in result.stdout


def test_an_answer_without_media_where_the_source_had_an_image_fails(stub, tmp_path):
    ents = entries()
    ents[0]["answer"] = "Hier"
    result = run(stub, tmp_path, categories(), ents)
    assert result.returncode == 1 and "FAIL" in result.stdout and "media:" in result.stdout


def test_a_wrong_published_flag_fails(stub, tmp_path):
    cats = categories()
    cats[0]["published"] = False
    result = run(stub, tmp_path, cats, entries())
    assert result.returncode == 1 and "FAIL" in result.stdout


def test_an_extra_imported_category_fails_and_names_it(stub, tmp_path):
    cats = categories() + [{"id": "C9", "reference": "eventula:help-category:9", "title": "Alt", "slug": "alt", "published": True}]
    result = run(stub, tmp_path, cats, entries())
    assert result.returncode == 1
    assert "FAIL" in result.stdout and "eventula:help-category:9" in result.stdout


def test_a_console_made_category_and_entry_are_not_failures(stub, tmp_path):
    cats = categories() + [{"id": "C8", "reference": None, "title": "Neu", "slug": "neu", "published": True},
                           {"id": "C7", "reference": "console:1", "title": "Neu2", "slug": "neu2", "published": True}]
    ents = entries() + [{"id": "E99", "reference": None, "categoryReference": None, "slug": "x", "answer": "y", "published": True}]
    result = run(stub, tmp_path, cats, ents)
    assert result.returncode == 0, result.stdout + result.stderr
