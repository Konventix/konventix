#!/usr/bin/env python3
"""Preload closure per Inertia page, computed from a Vite manifest.

Usage: closure.py <manifest.json> <page>...
       closure.py public/build/manifest.json welcome auth/Login settings/Index

A page is the Inertia component name (case-sensitive, no extension). The
closure is what `@vite([...])` preloads: resources/js/app.ts, the page chunk
and the layout chunks that app-modules/platform/src/Modules/inertia-layouts.json
assigns to the page, followed through every static `imports` edge. It matches
the live <link rel="modulepreload"> tags exactly.
"""
import json
import os
import sys

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
LAYOUTS = os.path.join(ROOT, "app-modules/platform/src/Modules/inertia-layouts.json")


def layout_entries(component, layouts):
    for prefix, paths in layouts["prefixes"].items():
        if component.startswith(prefix):
            return paths
    return layouts["default"]


def page_key(manifest, component):
    for key in manifest:
        if key.endswith("/pages/" + component + ".vue") and (
            key.startswith("resources/js/pages/") or key.startswith("app-modules/")
        ):
            return key
    return None


def closure(manifest, entries):
    seen, css = set(), set()
    stack = [e for e in entries if e in manifest]
    while stack:
        key = stack.pop()
        if key in seen:
            continue
        seen.add(key)
        css.update(manifest[key].get("css", []))
        stack.extend(manifest[key].get("imports", []))
    return seen, css


def page_closure(manifest, component, layouts=None):
    """Return (page_key or None, chunk keys, css files) for one page."""
    if layouts is None:
        layouts = json.load(open(LAYOUTS))
    key = page_key(manifest, component)
    entries = ["resources/js/app.ts"] + ([key] if key else [])
    entries += layout_entries(component, layouts)
    seen, css = closure(manifest, entries)
    return key, seen, css


def main(argv):
    if len(argv) < 3:
        print(__doc__)
        return 2
    manifest = json.load(open(argv[1]))
    print(f"manifest entries: {len(manifest)}")
    for component in argv[2:]:
        key, seen, css = page_closure(manifest, component)
        print(
            f"  {component:36s} page={'ok' if key else 'MISSING'} "
            f"js-chunks={len(seen):4d} css={len(css)}"
        )
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
