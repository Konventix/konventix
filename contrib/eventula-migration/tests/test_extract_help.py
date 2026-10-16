import base64
import importlib.util
import os
import shutil
from pathlib import Path

import pytest

HERE = Path(__file__).resolve().parent.parent
PNG = base64.b64encode(base64.b64decode(
    "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=="
)).decode()


@pytest.fixture(scope="module")
def extract(tmp_path_factory):
    os.environ.setdefault("EVENTULA_MYSQL_PW_FILE", str(tmp_path_factory.mktemp("pw") / "pw"))
    spec = importlib.util.spec_from_file_location("extract_help", HERE / "extract-help.py")
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def html_with_image(filename="plan.png", extra=""):
    return (f'<p>Zeile eins<br>Zeile zwei</p><p><img src="data:image/png;base64,{PNG}" data-filename="{filename}" '
            f'style="width: 200px;"> {extra}</p>')


def test_a_base64_image_becomes_a_placeholder_and_a_file(extract):
    html, images = extract.extract_images(html_with_image(), entry_id=14)
    assert "base64" not in html
    assert '<img src="image:plan.png"' in html
    assert images == [{"name": "plan.png", "bytes": base64.b64decode(PNG), "alt": ""}]
    assert images[0]["bytes"].startswith(b"\x89PNG")


def test_names_are_made_safe_and_unique_within_an_entry(extract):
    two = html_with_image("Mein Plan (1).png") + html_with_image("Mein Plan (1).png")
    _, images = extract.extract_images(two, entry_id=14)
    names = [image["name"] for image in images]
    assert names[0] != names[1]
    assert all(extract.SAFE_NAME.fullmatch(name) and name.endswith(".png") for name in names)


def test_a_remote_image_is_left_alone_and_flagged(extract):
    html, images = extract.extract_images('<p><img src="https://example.test/a.png"></p>', entry_id=1)
    assert 'src="https://example.test/a.png"' in html and images == []
    assert "external image" in " ".join(extract.review_flags(html, "![](https://example.test/a.png)"))


def test_the_entry_content_survives_tabs_and_newlines_through_hex(extract):
    html = "<p>a\tb\nc</p>"
    assert extract.decode_content(html.encode().hex()) == html


def test_parse_rows_decodes_the_hex_content(extract):
    rows = extract.parse_rows([["14", "1", "Frage?", "frage", "<p>x</p>".encode().hex()]])
    assert rows == [{"legacy_id": 14, "category_id": 1, "display_name": "Frage?", "nice_name": "frage", "content": "<p>x</p>"}]


def test_a_nice_name_that_is_no_slug_stops_the_extract(extract):
    with pytest.raises(SystemExit, match="Äh Was!"):
        extract.check_slug("Äh Was!", "Eintrag 15")
    extract.check_slug("wie-komme-ich-hin", "Eintrag 15")


def test_a_slug_over_140_characters_stops_the_extract(extract):
    extract.check_slug("a" * 140, "Eintrag 15")
    with pytest.raises(SystemExit, match="140"):
        extract.check_slug("a" * 141, "Eintrag 15")


@pytest.mark.skipif(shutil.which("pandoc") is None, reason="pandoc is not installed")
def test_pandoc_keeps_breaks_links_tables_and_the_image_placeholder(extract):
    source = (html_with_image(extra='<a href="https://example.test/x">Link</a>')
              + "<table><tr><th>a</th><th>b</th></tr><tr><td>1</td><td>2</td></tr></table>")
    html, _ = extract.extract_images(source, entry_id=14)
    markdown = extract.html_to_markdown(html)

    assert "![](image:plan.png)" in markdown
    assert "[Link](https://example.test/x)" in markdown
    assert "| a | b |" in markdown or "| a   | b   |" in markdown
    assert "Zeile eins" in markdown and "Zeile zwei" in markdown
    assert "Zeile eins Zeile zwei" not in markdown          # the <br> did not collapse into a space
    assert extract.review_flags(html, markdown) == []


def test_review_flags_name_what_pandoc_drops_silently(extract):
    html = '<p>Video:</p><iframe src="https://example.test/v"></iframe><p><a href="/a">A</a> <a href="/b">B</a></p>'
    markdown = "Video:\n\n[A](/a) B\n"
    flags = extract.review_flags(html, markdown)
    assert any("iframe" in flag for flag in flags)
    assert any("links" in flag for flag in flags)            # 2 in the HTML, 1 in the Markdown


def test_a_table_without_pipes_in_the_markdown_is_flagged(extract):
    flags = extract.review_flags("<table><tr><td>1</td></tr></table>", "1\n")
    assert any("table lost" in flag for flag in flags)


def test_the_converter_loads_without_the_mysql_password_variable():
    # --convert-help runs without the throwaway MySQL; only extracting needs
    # EVENTULA_MYSQL_PW_FILE (staging import of 2026-10-16 tripped on this).
    import subprocess
    import sys

    env = {k: v for k, v in os.environ.items() if k != "EVENTULA_MYSQL_PW_FILE"}
    script = (
        "import importlib.util, sys;"
        f"spec = importlib.util.spec_from_file_location('eh', {str(HERE / 'extract-help.py')!r});"
        "m = importlib.util.module_from_spec(spec); spec.loader.exec_module(m)"
    )
    result = subprocess.run([sys.executable, "-I", "-c", script], env=env, capture_output=True, text=True)
    assert result.returncode == 0, result.stderr
