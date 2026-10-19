#!/usr/bin/env python3
"""Build, check and preview `konventix.plan/v1` seating plan documents.

Stdlib only. Three subcommands:

  build   spec.json -o plan.json [--svg preview.svg]
          Expand a compact layout spec (zones, groups with a layout, fixtures,
          annotations) into a full document with every place spelled out, the
          way the editor's group generator would (generator.ts), then check it.
  check   plan.json [--categories cat.json]
          Run the server's structural invariants (PlanInvariants) and its
          non-blocking warnings (PlanWarnings) on any document.
  svg     plan.json -o preview.svg
          Render the world geometry for a human to eyeball before import.

The geometry mirrors app-modules/resources/src/Plans (WorldTransform,
PlanGeometry::worldBox, Box::overlaps/contains) so a clean `check` here means
the import sees no violation and no warning there. It does not know which
category ids exist in the target event; `--categories` (a JSON list of ids)
closes that gap when you have them.
"""

from __future__ import annotations

import argparse
import json
import math
import os
import re
import sys
import time
from collections import Counter

SCHEMA = 'konventix.plan/v1'
PLACEHOLDER_CATEGORY = '00000000000000000000000000'
MAX_ELEMENTS = 2000
EPSILON = 0.5  # Box::EPSILON is a sub-millimetre tolerance; integers make it moot

KINDS = {'zone', 'group', 'place', 'fixture', 'annotation'}
SHAPES = {'point', 'rect', 'ellipse', 'polygon'}
FIXTURE_TYPES = {'table', 'counter', 'stage', 'wall', 'pillar', 'custom'}
TOKENS = {'chart-1', 'chart-2', 'chart-3', 'chart-4', 'chart-5', 'accent', 'success', 'warning', 'danger'}
ULID_RE = re.compile(r'^[0-7][0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{25}$')
CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ'


# ---------------------------------------------------------------- ids

_last_ms = 0
_last_rand = 0


def new_ulid() -> str:
    """Monotonic ULID: ids minted in one run sort in creation order."""
    global _last_ms, _last_rand
    ms = int(time.time() * 1000)
    if ms <= _last_ms:
        ms = _last_ms
        _last_rand += 1
    else:
        _last_rand = int.from_bytes(os.urandom(10), 'big') >> 1
    _last_ms = ms
    value = (ms << 80) | (_last_rand & ((1 << 80) - 1))
    return ''.join(CROCKFORD[(value >> (5 * i)) & 31] for i in reversed(range(26)))


# ---------------------------------------------------------------- elements

def element(kind: str, **fields) -> dict:
    """A PlanElementData with every key present, defaults as the server has them."""
    base = {
        'id': new_ulid(), 'kind': kind, 'parentId': None, 'ref': None, 'label': None,
        'layer': 'default', 'x': 0, 'y': 0, 'rotation': 0, 'shape': {'type': 'point'},
        'locked': False, 'originId': None, 'token': None, 'layout': None, 'labelSchema': None,
        'resourceTypeId': None, 'accessible': False, 'detached': False, 'blocked': False,
        'fixtureType': None, 'text': None, 'fontSizeMm': None,
    }
    base.update(fields)
    return base


def shape_of(node: dict, default: dict | None = None) -> dict:
    if 'shape' in node:
        return dict(node['shape'])
    if 'points' in node:
        return {'type': 'polygon', 'points': node['points']}
    if 'rx' in node or 'ry' in node or 'radius' in node:
        return {k: node[k] for k in ('rx', 'ry', 'radius') if k in node} | {'type': 'ellipse'}
    if 'w' in node and 'h' in node:
        return {'type': 'rect', 'w': node['w'], 'h': node['h']}
    if default is not None:
        return dict(default)
    return {'type': 'point'}


def render_label(schema: str, row: str, n: int, col: int) -> str:
    """generator.ts renderLabel: {row}, {n}, {col}, optional :0<width> padding."""
    def sub(m: re.Match) -> str:
        name, pad = m.group(1), m.group(2)
        value = row if name == 'row' else str(n if name == 'n' else col)
        return value if pad is None else value.rjust(int(pad), '0')
    return re.sub(r'\{(row|n|col)(?::0(\d))?\}', sub, schema)


def layout_slots(layout: dict) -> list[dict]:
    """generator.ts layoutSlots: linear = one row, grid = row-major."""
    if layout['type'] == 'linear':
        return [{'x': i * layout['spacing'], 'y': 0, 'row': 1, 'col': i + 1}
                for i in range(max(0, layout.get('count') or 0))]
    row_spacing = layout.get('rowSpacing') or layout['spacing']
    return [{'x': c * layout['spacing'], 'y': r * row_spacing, 'row': r + 1, 'col': c + 1}
            for r in range(max(0, layout.get('rows') or 0))
            for c in range(max(0, layout.get('cols') or 0))]


def build(spec: dict) -> dict:
    categories = spec.get('categories', {})
    elements: list[dict] = []

    def category(key: str | None, where: str) -> str:
        if key is None:
            raise SystemExit(f'{where}: a place needs a category')
        if key in categories:
            return categories[key]
        if ULID_RE.match(key):
            return key
        raise SystemExit(f'{where}: unknown category key {key!r} (add it to "categories")')

    def walk(node: dict, parent_id: str | None, inherited_category: str | None) -> None:
        kind = node.get('kind')
        if kind not in KINDS:
            raise SystemExit(f'unknown kind {kind!r} in {json.dumps(node)[:120]}')
        where = node.get('ref') or node.get('label') or kind
        common = {
            'parentId': parent_id, 'ref': node.get('ref'), 'label': node.get('label'),
            'x': int(node.get('x', 0)), 'y': int(node.get('y', 0)),
            'rotation': node.get('rotation', 0), 'locked': bool(node.get('locked', False)),
            'layer': node.get('layer', 'default'),
        }
        if 'id' in node:
            common['id'] = node['id']

        if kind == 'zone':
            el = element('zone', **common, shape=shape_of(node), token=node.get('token'))
            elements.append(el)
            for child in node.get('children', []):
                walk(child, el['id'], node.get('category', inherited_category))

        elif kind == 'group':
            layout = node['layout']
            layout = {'type': layout['type'], 'spacing': layout['spacing'],
                      'count': layout.get('count'), 'rows': layout.get('rows'), 'cols': layout.get('cols'),
                      'rowSpacing': layout.get('rowSpacing'), 'startIndex': layout.get('startIndex', 1)}
            schema = {'row': '{row}', 'place': '{row}-{n:02}'} | node.get('labelSchema', {})
            place_shape = shape_of(node.get('place', {}), {'type': 'rect', 'w': 800, 'h': 800})
            slots = layout_slots(layout)
            if not slots:
                raise SystemExit(f'{where}: the layout yields no places')
            if place_shape['type'] == 'rect':
                group_shape = {'type': 'rect',
                               'w': max(s['x'] for s in slots) + place_shape['w'],
                               'h': max(s['y'] for s in slots) + place_shape['h']}
            else:
                group_shape = shape_of(node, {'type': 'point'})
            group_category = node.get('category', inherited_category)
            el = element('group', **common, shape=group_shape, layout=layout, labelSchema=schema)
            elements.append(el)
            accessible = set(node.get('accessible', []))
            blocked = set(node.get('blocked', []))
            overrides = node.get('categoryOverrides', {})
            group_label = node.get('label') or ''
            for index, slot in enumerate(slots):
                row_label = render_label(schema['row'], group_label, slot['row'], slot['col'])
                label = render_label(schema['place'], row_label, layout['startIndex'] + index, slot['col'])
                elements.append(element(
                    'place', parentId=el['id'], ref=label, label=label, x=slot['x'], y=slot['y'],
                    shape=dict(place_shape),
                    resourceTypeId=category(overrides.get(label, group_category), f'{where}/{label}'),
                    accessible=label in accessible, blocked=label in blocked,
                ))
            for child in node.get('children', []):
                if child.get('kind') == 'place':
                    child = child | {'detached': True}
                walk(child, el['id'], group_category)

        elif kind == 'place':
            elements.append(element(
                'place', **common, shape=shape_of(node, {'type': 'rect', 'w': 800, 'h': 800}),
                resourceTypeId=category(node.get('category', inherited_category), where),
                accessible=bool(node.get('accessible', False)), blocked=bool(node.get('blocked', False)),
                detached=bool(node.get('detached', False)),
            ))

        elif kind == 'fixture':
            el = element('fixture', **common, shape=shape_of(node, {'type': 'rect', 'w': 1600, 'h': 800}),
                         fixtureType=node.get('fixtureType', 'custom'), token=node.get('token'))
            elements.append(el)
            for child in node.get('children', []):
                walk(child, el['id'], inherited_category)

        elif kind == 'annotation':
            elements.append(element('annotation', **common, shape={'type': 'point'},
                                    text=node.get('text'), fontSizeMm=node.get('fontSizeMm', 300)))

    for node in spec['elements']:
        walk(node, None, spec.get('category'))

    return {'schema': SCHEMA, 'elements': elements}


# ---------------------------------------------------------------- geometry

class Transform:
    """WorldTransform: SVG-style matrix, child = parent · translate · rotate."""

    def __init__(self, a=1.0, b=0.0, c=0.0, d=1.0, e=0.0, f=0.0):
        self.a, self.b, self.c, self.d, self.e, self.f = a, b, c, d, e, f

    def child(self, x, y, rotation) -> 'Transform':
        rad = math.radians(rotation)
        cos, sin = math.cos(rad), math.sin(rad)
        return Transform(
            self.a * cos + self.c * sin, self.b * cos + self.d * sin,
            -self.a * sin + self.c * cos, -self.b * sin + self.d * cos,
            self.a * x + self.c * y + self.e, self.b * x + self.d * y + self.f,
        )

    def apply(self, x, y):
        return self.a * x + self.c * y + self.e, self.b * x + self.d * y + self.f


def local_corners(shape: dict) -> list[tuple[float, float]]:
    t = shape.get('type')
    if t == 'rect':
        w, h = shape.get('w') or 0, shape.get('h') or 0
        return [(0, 0), (w, 0), (w, h), (0, h)]
    if t == 'ellipse':
        rx = shape.get('rx') or shape.get('radius') or 0
        ry = shape.get('ry') or shape.get('radius') or 0
        return [(-rx, -ry), (rx, -ry), (rx, ry), (-rx, ry)]
    if t == 'polygon':
        return [tuple(p) for p in (shape.get('points') or [[0, 0]])]
    return [(0, 0)]


class Geometry:
    def __init__(self, document: dict):
        self.by_id = {e['id']: e for e in document['elements']}
        self._tf: dict[str, Transform] = {}

    def transform(self, id_: str, _depth=0) -> Transform:
        if id_ in self._tf:
            return self._tf[id_]
        el = self.by_id.get(id_)
        if el is None or _depth > 64:
            return Transform()
        pid = el.get('parentId')
        parent = self.transform(pid, _depth + 1) if pid and pid != id_ and pid in self.by_id else Transform()
        self._tf[id_] = parent.child(el['x'], el['y'], el.get('rotation') or 0)
        return self._tf[id_]

    def world_points(self, id_: str) -> list[tuple[float, float]]:
        tf = self.transform(id_)
        return [tf.apply(x, y) for x, y in local_corners(self.by_id[id_]['shape'])]

    def box(self, id_: str) -> tuple[float, float, float, float]:
        pts = self.world_points(id_)
        xs, ys = [p[0] for p in pts], [p[1] for p in pts]
        return min(xs), min(ys), max(xs), max(ys)

    def ancestor(self, id_: str, kind: str) -> dict | None:
        seen = set()
        cur = self.by_id[id_].get('parentId')
        while cur and cur in self.by_id and cur not in seen:
            seen.add(cur)
            if self.by_id[cur]['kind'] == kind:
                return self.by_id[cur]
            cur = self.by_id[cur].get('parentId')
        return None

    def bounds(self):
        boxes = [self.box(i) for i in self.by_id]
        if not boxes:
            return None
        return (min(b[0] for b in boxes), min(b[1] for b in boxes),
                max(b[2] for b in boxes), max(b[3] for b in boxes))


def overlaps(a, b) -> bool:
    return (min(a[2], b[2]) - max(a[0], b[0]) > EPSILON
            and min(a[3], b[3]) - max(a[1], b[1]) > EPSILON)


def contains(outer, inner) -> bool:
    return (inner[0] >= outer[0] - EPSILON and inner[1] >= outer[1] - EPSILON
            and inner[2] <= outer[2] + EPSILON and inner[3] <= outer[3] + EPSILON)


# ---------------------------------------------------------------- check

ALLOWED_PARENTS = {
    'zone': {None, 'zone'},
    'group': {None, 'zone', 'group'},
    'place': {None, 'zone', 'group'},
    'fixture': {None, 'zone', 'group'},
    'annotation': {None, 'zone', 'group', 'place', 'fixture', 'annotation'},
}


def check(document: dict, known_categories: set[str] | None = None) -> tuple[list[str], list[str]]:
    errors: list[str] = []
    warnings: list[str] = []

    if document.get('schema') != SCHEMA:
        errors.append(f'schema must be {SCHEMA!r}')
    elements = document.get('elements')
    if not isinstance(elements, list):
        return errors + ['elements must be a list'], warnings
    if len(elements) > MAX_ELEMENTS:
        errors.append(f'{len(elements)} elements; v1 is designed for at most {MAX_ELEMENTS}')

    by_id: dict[str, dict] = {}
    for i, el in enumerate(elements):
        p = f'elements.{i}'
        if not ULID_RE.match(str(el.get('id', ''))):
            errors.append(f'{p}.id is not a ULID')
        if el.get('id') in by_id:
            errors.append(f'{p}.id is used more than once')
        by_id.setdefault(el.get('id'), el)
        if el.get('kind') not in KINDS:
            errors.append(f'{p}.kind {el.get("kind")!r} is not one of {sorted(KINDS)}')
        for key in ('x', 'y'):
            if not isinstance(el.get(key), int) or isinstance(el.get(key), bool):
                errors.append(f'{p}.{key} must be an integer (millimetres)')
        shape = el.get('shape') or {}
        if shape.get('type') not in SHAPES:
            errors.append(f'{p}.shape.type {shape.get("type")!r} is not one of {sorted(SHAPES)}')
        for key in ('w', 'h', 'radius', 'rx', 'ry'):
            v = shape.get(key)
            if v is not None and (not isinstance(v, int) or v < 1):
                errors.append(f'{p}.shape.{key} must be an integer >= 1')
        if shape.get('type') == 'rect' and (not shape.get('w') or not shape.get('h')):
            errors.append(f'{p}.shape: a rect needs w and h')
        if shape.get('type') == 'polygon' and len(shape.get('points') or []) < 3:
            errors.append(f'{p}.shape.points: a polygon needs at least three points')
        for pt in shape.get('points') or []:
            if not (isinstance(pt, list) and len(pt) == 2 and all(isinstance(c, int) for c in pt)):
                errors.append(f'{p}.shape.points: every point is [int, int]')
                break
        if el.get('ref') is not None and len(el['ref']) > 64:
            errors.append(f'{p}.ref is longer than 64 characters')
        if el.get('label') is not None and len(el['label']) > 255:
            errors.append(f'{p}.label is longer than 255 characters')
        if el.get('token') is not None and el['token'] not in TOKENS:
            errors.append(f'{p}.token {el["token"]!r} is not one of {sorted(TOKENS)}')
        if el.get('fixtureType') is not None and el['fixtureType'] not in FIXTURE_TYPES:
            errors.append(f'{p}.fixtureType {el["fixtureType"]!r} is not one of {sorted(FIXTURE_TYPES)}')
        if el.get('text') is not None and len(el['text']) > 500:
            errors.append(f'{p}.text is longer than 500 characters')

    refs: set[str] = set()
    for i, el in enumerate(elements):
        p = f'elements.{i}'
        pid = el.get('parentId')
        if pid is not None:
            parent = by_id.get(pid)
            if parent is None:
                errors.append(f'{p}.parentId: parent element does not exist')
            elif parent.get('kind') not in ALLOWED_PARENTS.get(el.get('kind'), set()):
                errors.append(f'{p}.parentId: a {el.get("kind")} may not be placed inside a {parent.get("kind")}')
            else:
                seen, cur = set(), pid
                while cur is not None and cur in by_id and cur not in seen:
                    if cur == el.get('id'):
                        errors.append(f'{p}.parentId: element is its own ancestor')
                        break
                    seen.add(cur)
                    cur = by_id[cur].get('parentId')
        if el.get('ref') is not None:
            if el['ref'] in refs:
                errors.append(f'{p}.ref {el["ref"]!r} is used more than once (refs are unique across ALL elements)')
            refs.add(el['ref'])
        if el.get('kind') == 'place':
            rt = el.get('resourceTypeId')
            if rt is None:
                errors.append(f'{p}.resourceTypeId: a place needs a category')
            elif not ULID_RE.match(rt):
                errors.append(f'{p}.resourceTypeId is not a ULID')
            elif known_categories is not None and rt not in known_categories:
                errors.append(f'{p}.resourceTypeId {rt} is not a category of the target event')

    if errors:
        return errors, warnings

    geo = Geometry(document)
    places = [e for e in elements if e['kind'] == 'place']
    zones = [e for e in elements if e['kind'] == 'zone']
    name = {e['id']: e.get('ref') or e.get('label') or e['id'] for e in elements}

    by_zone: dict[str, list[dict]] = {}
    for pl in places:
        z = geo.ancestor(pl['id'], 'zone')
        if z is not None:
            by_zone.setdefault(z['id'], []).append(pl)
    for members in by_zone.values():
        boxes = [(m['id'], geo.box(m['id'])) for m in members]
        boxes.sort(key=lambda b: b[1][0])
        for i, (ida, a) in enumerate(boxes):  # sweep on x: same result, no n^2 on big halls
            for idb, b in boxes[i + 1:]:
                if b[0] >= a[2]:
                    break
                if overlaps(a, b):
                    warnings.append(f'overlap: places {name[ida]} and {name[idb]} overlap')

    if zones:
        zone_boxes = [geo.box(z['id']) for z in zones]
        for pl in places:
            if not any(contains(zb, geo.box(pl['id'])) for zb in zone_boxes):
                warnings.append(f'outside_zone: place {name[pl["id"]]} lies outside every zone')

    return errors, warnings


def summary(document: dict) -> str:
    els = document['elements']
    kinds = Counter(e['kind'] for e in els)
    cats = Counter(e['resourceTypeId'] for e in els if e['kind'] == 'place')
    flags = Counter(k for e in els if e['kind'] == 'place' for k in ('accessible', 'blocked') if e.get(k))
    geo = Geometry(document)
    b = geo.bounds()
    lines = [f'elements: {len(els)}  ' + '  '.join(f'{k}={v}' for k, v in sorted(kinds.items()))]
    for cat, n in cats.most_common():
        hint = '  (placeholder: map it on import)' if cat == PLACEHOLDER_CATEGORY else ''
        lines.append(f'  category {cat}: {n} places{hint}')
    if flags:
        lines.append('  ' + '  '.join(f'{k}={v}' for k, v in flags.items()))
    if b is not None:
        w = max(1000, math.ceil(b[2] / 1000) * 1000 + 1000)
        h = max(1000, math.ceil(b[3] / 1000) * 1000 + 1000)
        lines.append(f'world bounds: x {b[0]:.0f}..{b[2]:.0f} mm, y {b[1]:.0f}..{b[3]:.0f} mm '
                     f'-> canvas after import {w} x {h} mm')
        if b[0] < 0 or b[1] < 0:
            lines.append('  note: something lies left of / above the origin; the canvas starts at 0,0')
    return '\n'.join(lines)


# ---------------------------------------------------------------- svg

def to_svg(document: dict) -> str:
    geo = Geometry(document)
    b = geo.bounds() or (0, 0, 1000, 1000)
    pad = 500
    vb = (min(0, b[0]) - pad, min(0, b[1]) - pad, b[2] - min(0, b[0]) + 2 * pad, b[3] - min(0, b[1]) + 2 * pad)
    fill = {'zone': '#eef3fb', 'group': 'none', 'place': '#cfe3c8', 'fixture': '#d9d4cc'}
    stroke = {'zone': '#6b86b3', 'group': '#999', 'place': '#3b6b2f', 'fixture': '#7a6f60'}
    scale = min(2000, vb[2] / 10) / vb[2]
    out = [f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="{" ".join(f"{v:.0f}" for v in vb)}" '
           f'width="{vb[2] * scale:.0f}" height="{vb[3] * scale:.0f}" font-family="sans-serif">',
           f'<rect x="{vb[0]:.0f}" y="{vb[1]:.0f}" width="{vb[2]:.0f}" height="{vb[3]:.0f}" fill="#fff"/>']
    order = {'zone': 0, 'fixture': 1, 'group': 2, 'place': 3, 'annotation': 4}
    for el in sorted(document['elements'], key=lambda e: order.get(e['kind'], 9)):
        k = el['kind']
        if k == 'annotation':
            x, y = geo.transform(el['id']).apply(0, 0)
            out.append(f'<text x="{x:.0f}" y="{y:.0f}" font-size="{el.get("fontSizeMm") or 300}" '
                       f'text-anchor="middle" fill="#333">{_esc(el.get("text") or "")}</text>')
            continue
        pts = geo.world_points(el['id'])
        f = fill.get(k, 'none')
        if k == 'place' and el.get('blocked'):
            f = '#e6b8b8'
        elif k == 'place' and el.get('accessible'):
            f = '#b8d4ee'
        dash = ' stroke-dasharray="80 60"' if k == 'group' else ''
        if el['shape']['type'] == 'ellipse':
            cx, cy = geo.transform(el['id']).apply(0, 0)
            s = el['shape']
            rx, ry = s.get('rx') or s.get('radius') or 0, s.get('ry') or s.get('radius') or 0
            out.append(f'<ellipse cx="{cx:.0f}" cy="{cy:.0f}" rx="{rx}" ry="{ry}" fill="{f}" stroke="{stroke.get(k, "#333")}" stroke-width="20"/>')
        elif len(pts) > 1:
            out.append(f'<polygon points="{" ".join(f"{x:.0f},{y:.0f}" for x, y in pts)}" fill="{f}" '
                       f'stroke="{stroke.get(k, "#333")}" stroke-width="20"{dash}/>')
        label = el.get('label') or el.get('ref')
        if label and k in ('place', 'fixture', 'zone'):
            xs, ys = [p[0] for p in pts], [p[1] for p in pts]
            cx, cy = sum(xs) / len(xs), sum(ys) / len(ys)
            size = {'place': 180, 'fixture': 250, 'zone': 400}[k]
            if k == 'zone':
                cx, cy = min(xs) + 200, min(ys) + 450
                anchor = 'start'
            else:
                anchor = 'middle'
                cy += size / 3
            out.append(f'<text x="{cx:.0f}" y="{cy:.0f}" font-size="{size}" text-anchor="{anchor}" fill="#222">{_esc(label)}</text>')
    out.append('</svg>')
    return '\n'.join(out)


def _esc(s: str) -> str:
    return s.replace('&', '&amp;').replace('<', '&lt;').replace('>', '&gt;')


# ---------------------------------------------------------------- cli

def _report(document: dict, known: set[str] | None) -> int:
    errors, warnings = check(document, known)
    print(summary(document) if not errors else f'elements: {len(document.get("elements") or [])}')
    for e in errors:
        print(f'ERROR   {e}')
    for w in warnings[:50]:
        print(f'WARNING {w}')
    if len(warnings) > 50:
        print(f'WARNING ... and {len(warnings) - 50} more')
    print(f'{len(errors)} error(s), {len(warnings)} warning(s)')
    return 1 if errors else 0


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = ap.add_subparsers(dest='cmd', required=True)
    b = sub.add_parser('build')
    b.add_argument('spec')
    b.add_argument('-o', '--out', required=True)
    b.add_argument('--svg')
    b.add_argument('--categories', help='JSON file with a list of the target event\'s category ULIDs')
    c = sub.add_parser('check')
    c.add_argument('plan')
    c.add_argument('--categories')
    s = sub.add_parser('svg')
    s.add_argument('plan')
    s.add_argument('-o', '--out', required=True)
    args = ap.parse_args()

    known = None
    if getattr(args, 'categories', None):
        with open(args.categories) as fh:
            known = set(json.load(fh))

    if args.cmd == 'build':
        with open(args.spec) as fh:
            document = build(json.load(fh))
        with open(args.out, 'w') as fh:
            json.dump(document, fh, indent=2)
            fh.write('\n')
        if args.svg:
            with open(args.svg, 'w') as fh:
                fh.write(to_svg(document))
        return _report(document, known)

    with open(args.plan) as fh:
        document = json.load(fh)
    if args.cmd == 'check':
        return _report(document, known)
    with open(args.out, 'w') as fh:
        fh.write(to_svg(document))
    return 0


if __name__ == '__main__':
    sys.exit(main())
