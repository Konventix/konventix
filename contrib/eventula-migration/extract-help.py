#!/usr/bin/env python3
"""Zieht die Hilfeseiten (FAQ) als NDJSON, Bilder und HTML-Dateien.

Zwei Kategorien (`help_category`) und die Fragen dazu (`help_category_entrys`). Eventula kennt
keine Reihenfolge-Spalte: die Position ist die Reihenfolge nach `id`. Ein Eintrag hat keinen
eigenen Status, er ist so sichtbar wie seine Kategorie.

    python3 extract-help.py --html-dir work/help > work/help.ndjson
    python3 extract-help.py --convert work/help/14.html        # schreibt 14.md (pandoc), meldet Lesehinweise

Je Eintrag entsteht `DIR/<id>.html` (eingebettete Bilder sind durch `<img src="image:NAME">`
ersetzt) und `DIR/images/<id>/<NAME>`. Die Kategorien stehen in der NDJSON zuerst.
Die `nice_name` der Eintraege werden unveraendert als Slug uebernommen (alte Links:
sxlan.de/help#<nice_name>); ist einer kein gueltiger Slug, bricht der Auszug ab.
"""

from __future__ import annotations

import argparse
import base64
import html as html_lib
import json
import os
import re
import subprocess
import sys
from pathlib import Path

CONTAINER = os.environ.get("EVENTULA_CONTAINER", "eventula-mig")

CATEGORY_QUERY = """
select id, name, slug, coalesce(description,''), status from help_category order by id
"""

# `hex(content)`: der HTML-Inhalt traegt Tabs und Zeilenumbrueche, `mysql --raw` gaebe sie als Feldtrenner aus.
ENTRY_QUERY = """
select e.id, e.help_category_id, coalesce(e.display_name,''), coalesce(e.nice_name,''), hex(e.content)
  from help_category_entrys e order by e.help_category_id, e.id
"""

SAFE_NAME = re.compile(r"[A-Za-z0-9._-]{1,100}")
SLUG = re.compile(r"[a-z0-9]+(?:-[a-z0-9]+)*")
MIME_EXT = {"image/png": "png", "image/jpeg": "jpg", "image/gif": "gif", "image/webp": "webp"}
_IMG = re.compile(r"<img\b[^>]*>", re.I | re.S)
_ATTR = re.compile(r"""([A-Za-z_:][-A-Za-z0-9_:.]*)\s*=\s*(?:"([^"]*)"|'([^']*)')""")
_DATA = re.compile(r"^data:(image/[a-z0-9.+-]+);base64,(.+)$", re.I | re.S)


def mysql(sql: str) -> list[list[str]]:
    password_file = os.environ.get("EVENTULA_MYSQL_PW_FILE")
    if not password_file:
        sys.exit("STOP: EVENTULA_MYSQL_PW_FILE is not set; extracting needs the throwaway MySQL of step 1")
    password = Path(password_file).read_text().strip()
    out = subprocess.run(
        ["docker", "exec", "-i", CONTAINER, "mysql",
         "-uroot", f"-p{password}", "--default-character-set=utf8mb4",
         "-N", "--raw", "eventula"],
        input=sql, capture_output=True, text=True, check=True,
    ).stdout
    return [line.split("\t") for line in out.splitlines() if line]


def decode_content(hex_text: str) -> str:
    return bytes.fromhex(hex_text).decode("utf-8")


def parse_rows(lines: list[list[str]]) -> list[dict]:
    """ENTRY_QUERY-Zeilen -> Eintraege; der Inhalt kommt als hex(content)."""
    return [{"legacy_id": int(i), "category_id": int(category), "display_name": name, "nice_name": nice,
             "content": decode_content(content) if content else ""}
            for i, category, name, nice, content in lines]


def check_slug(value: str, label: str) -> None:
    if not SLUG.fullmatch(value) or len(value) > 140:
        raise SystemExit(f"{label}: {value!r} ist kein gueltiger Slug (a-z, 0-9, Bindestriche, hoechstens 140 Zeichen); "
                         "der alte Link soll unveraendert weiterleben, also entscheidet ein Mensch ueber den Namen")


def _attrs(tag: str) -> dict[str, str]:
    return {m.group(1).lower(): m.group(2) if m.group(2) is not None else m.group(3) for m in _ATTR.finditer(tag)}


def _safe_name(raw: str, mime: str, taken: set[str]) -> str:
    stem = re.sub(r"[^A-Za-z0-9._-]+", "-", Path(raw or "bild").stem).strip("-.") or "bild"
    ext = MIME_EXT[mime]
    name, n = f"{stem[:90]}.{ext}", 2
    while name in taken:
        name, n = f"{stem[:86]}-{n}.{ext}", n + 1
    taken.add(name)
    return name


def extract_images(html: str, entry_id: int) -> tuple[str, list[dict]]:
    images: list[dict] = []
    taken: set[str] = set()

    def replace(match: re.Match) -> str:
        attrs = _attrs(match.group(0))
        data = _DATA.match(attrs.get("src", ""))
        if data is None:
            return match.group(0)                              # entfernte Bilder bleiben, review_flags meldet sie
        mime = data.group(1).lower()
        if mime not in MIME_EXT:
            raise SystemExit(f"Eintrag {entry_id}: Bildtyp {mime!r} wird nicht uebernommen (png, jpeg, gif, webp)")
        name = _safe_name(attrs.get("data-filename", ""), mime, taken)
        images.append({"name": name, "bytes": base64.b64decode(data.group(2)), "alt": attrs.get("alt", "")})
        return f'<img src="image:{name}" alt="{html_lib.escape(attrs.get("alt", ""))}">'

    return _IMG.sub(replace, html), images


def html_to_markdown(html: str) -> str:
    return subprocess.run(["pandoc", "-f", "html", "-t", "gfm-raw_html", "--wrap=none"],
                          input=html, capture_output=True, text=True, check=True).stdout


def review_flags(html: str, markdown: str) -> list[str]:
    flags = [f"<{tag}> in the HTML, pandoc drops it"
             for tag in ("iframe", "video", "audio", "script", "style", "object", "embed", "form")
             if re.search(rf"<{tag}\b", html, re.I)]
    html_links = len(re.findall(r"<a\s[^>]*href=", html, re.I))
    md_links = len(re.findall(r"\]\([^)]+\)", markdown)) - len(re.findall(r"!\[[^\]]*\]\([^)]+\)", markdown))
    if md_links < html_links:
        flags.append(f"links lost: {html_links} in the HTML, {md_links} in the Markdown")
    if re.search(r'<img\b[^>]*src="https?:', html, re.I):
        flags.append("external image (not uploaded, check that it still exists)")
    if re.search(r"<br\b", html, re.I) and not re.search(r"(\\\n|  \n)", markdown):
        flags.append("line breaks lost: <br> in the HTML, no hard break in the Markdown")
    if re.search(r"<table\b", html, re.I) and not any(line.startswith("|") for line in markdown.splitlines()):
        flags.append("table lost: <table> in the HTML, no pipe table in the Markdown")
    if html.strip() and not markdown.strip():
        flags.append("the Markdown is empty")
    return flags


def convert(path: Path) -> None:
    html = path.read_text(encoding="utf-8")
    markdown = html_to_markdown(html)
    path.with_suffix(".md").write_text(markdown, encoding="utf-8")
    flags = review_flags(html, markdown)
    print(f"{path.stem}: {'; '.join(flags) if flags else 'ok'}")


def extract(html_dir: Path) -> None:
    categories = mysql(CATEGORY_QUERY)
    if not categories:
        raise SystemExit("help_category ist leer; der Auszug laeuft gegen die falsche Datenbank")
    entries = parse_rows(mysql(ENTRY_QUERY))
    if not entries:
        raise SystemExit("help_category_entrys ist leer; der Auszug laeuft gegen die falsche Datenbank")

    by_id: dict[int, dict] = {}
    for position, (cid, name, slug, description, status) in enumerate(categories):
        check_slug(slug, f"Kategorie {cid}")
        if status not in ("DRAFT", "PUBLISHED"):
            raise SystemExit(f"Kategorie {cid}: unbekannter Status {status!r}")
        by_id[int(cid)] = {"kind": "category", "legacy_id": int(cid), "name": name, "slug": slug,
                           "description": description, "status": status, "position": position}

    html_dir.mkdir(parents=True, exist_ok=True)
    lines: list[dict] = []
    next_position: dict[int, int] = {}
    total_images = 0
    seen_slugs: set[str] = set()
    for entry in entries:
        category = by_id.get(entry["category_id"])
        if category is None:
            raise SystemExit(f"Eintrag {entry['legacy_id']}: Kategorie {entry['category_id']} gibt es nicht")
        check_slug(entry["nice_name"], f"Eintrag {entry['legacy_id']}")
        if entry["nice_name"] in seen_slugs:
            raise SystemExit(f"Eintrag {entry['legacy_id']}: nice_name {entry['nice_name']!r} kommt zweimal vor")
        seen_slugs.add(entry["nice_name"])

        html, images = extract_images(entry["content"], entry["legacy_id"])
        (html_dir / f"{entry['legacy_id']}.html").write_text(html, encoding="utf-8")
        refs = []
        for image in images:
            target = html_dir / "images" / str(entry["legacy_id"]) / image["name"]
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(image["bytes"])
            refs.append({"name": image["name"], "file": f"images/{entry['legacy_id']}/{image['name']}", "alt": image["alt"]})
        total_images += len(refs)

        position = next_position.get(entry["category_id"], 0)
        next_position[entry["category_id"]] = position + 1
        lines.append({"legacy_id": entry["legacy_id"], "category_id": entry["category_id"], "category_slug": category["slug"],
                      "category_status": category["status"], "display_name": entry["display_name"],
                      "nice_name": entry["nice_name"], "position": position, "images": refs})

    for category in by_id.values():
        print(json.dumps(category, ensure_ascii=False))
    for line in lines:
        print(json.dumps(line, ensure_ascii=False))
    print(f"{len(by_id)} Kategorien, {len(lines)} Einträge, {total_images} Bilder", file=sys.stderr)


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--html-dir", type=Path)
    parser.add_argument("--convert", type=Path)
    args = parser.parse_args()
    if args.convert:
        convert(args.convert)
    elif args.html_dir:
        extract(args.html_dir)
    else:
        parser.error("--html-dir DIR or --convert FILE.html")


if __name__ == "__main__":
    main()
