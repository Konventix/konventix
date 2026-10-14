import importlib.util
import os
from pathlib import Path

import pytest

HERE = Path(__file__).resolve().parent.parent


@pytest.fixture(scope="module")
def extract(tmp_path_factory):
    os.environ.setdefault("EVENTULA_MYSQL_PW_FILE", str(tmp_path_factory.mktemp("pw") / "pw"))
    spec = importlib.util.spec_from_file_location("extract_events", HERE / "extract-events.py")
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def test_the_sx31_description_loses_its_tags_styles_and_link_targets(extract):
    html = ('<p>Auf ein Neues! Die 31. Edition der SXLAN!<br>Alle Infos gibt\'s auf der <a href="https://sxlan.de/events/sx31" '
            'target="_blank" style="font-family: sans-serif; font-weight: 300;">Event-Seite</a> und im '
            '<a href="https://sxlan.de/help" target="_blank">FAQ</a>.</p>')
    assert extract.plain_text(html) == "Auf ein Neues! Die 31. Edition der SXLAN!\nAlle Infos gibt's auf der Event-Seite und im FAQ."


def test_headings_and_paragraphs_become_lines_and_entities_are_decoded(extract):
    html = '<h1 class="">Die SXLAN geht in die 28. Runde!</h1><p class="">Spiel &amp; Spa&szlig;</p>'
    assert extract.plain_text(html) == "Die SXLAN geht in die 28. Runde!\nSpiel & Spaß"


@pytest.mark.parametrize("html", ["", "<p><br></p>", "   "])
def test_an_empty_description_stays_absent(extract, html):
    assert extract.plain_text(html) is None
