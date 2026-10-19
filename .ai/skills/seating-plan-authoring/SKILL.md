---
name: seating-plan-authoring
description: Create a seating plan (Sitzplan) as a `konventix.plan/v1` JSON document from a floor plan, sketch or verbal layout, check it, preview it and import it into Konventix (console upload, token API or `resources:plan-import`). Use when asked to build, convert, generate or import a seating plan, hall layout or seat map for an event.
argument-hint: <event> [floor plan, sketch or description]
---

# Seating plan authoring

A seating plan is one JSON document per plan, schema `konventix.plan/v1` (`app-modules/resources/src/Data/PlanDocumentData.php`). Importing it creates a **draft** plan for one event and projects every place into `resources` as a bookable seat. This skill turns a description of a hall into that document without hand-writing hundreds of elements:

1. Write a compact **spec** (zones, blocks with a layout, fixtures).
2. `scripts/plan.py build` expands it into the full document, with every place spelled out exactly as the editor's group generator would.
3. `scripts/plan.py check` runs the server's invariants and warnings locally. `--svg` draws a preview for a human to approve.
4. Import the document through one of the three paths, verify, and hand over for publishing.

The script is stdlib Python. Its geometry mirrors `app-modules/resources/src/Plans/` (`WorldTransform`, `PlanGeometry`, `Box`, `PlanInvariants`, `PlanWarnings`). A clean `check` means the import sees no violation and no warning. This was verified against the server's own classes on 2026-10-19.

## 1. Collect before you draw

Ask for what you cannot read off the material. Do not guess the bookable facts.

| Need | Why | Where it comes from |
|---|---|---|
| Target **event** (ULID or slug) and **brand** slug | A plan belongs to one event; the name is unique per event | Operator; token API `GET /brands/{brand}/events` |
| **Categories** of that event (`resource_types`, mode `unit`) and which places get which | Every place needs one; a non-`unit` category is refused | Operator; `GET /brands/{brand}/events/{event}/resource-types` |
| Hall dimensions, walls, pillars, stage, counters, exits | Zones and fixtures; places outside every zone are a warning | Floor plan PDF/image, venue, operator |
| Seat/table size and spacing | Defaults below; LAN tables vary | Operator, rental contract |
| Block naming and numbering (`A-01`, `Tisch 3 Platz 2`, ...) | `ref` is what people see on tickets and pick in the picker | Operator, last year's plan |
| Accessible places, places to block (orga, broken, sightline) | `accessible`, `blocked` flags | Operator |

Aisle widths, escape routes and fire-code distances are the operator's to confirm. Draw what you are given, and say in your hand-over which distances you assumed.

## 2. The document in one screen

- **Units:** integer **millimetres**. Origin top-left, **Y points down**. Rotation in degrees **clockwise** about the element's own origin.
- **Coordinates are relative to the parent.** A place at `x: 800` inside a group at `x: 1500` inside a zone at `x: 500` sits at world x 2800.
- **Shape origin:** `rect` and `polygon` hang from their **top-left** corner (`x,y`). `ellipse` and `point` sit on their **centre**.
- **Kinds and allowed parents:**
  - `zone`: root or another zone. Hall, room, area; `token` gives the fill colour.
  - `group`: root, zone or group. A block of places with `layout` + `labelSchema`.
  - `place`: root, zone or group. The bookable seat. **Needs `resourceTypeId`.**
  - `fixture`: root, zone or group. `fixtureType`: `table | counter | stage | wall | pillar | custom`.
  - `annotation`: any parent. `text` + `fontSizeMm`, point shape.
- **Tokens** (zone/fixture fill, never a hex value): `chart-1`..`chart-5`, `accent`, `success`, `warning`, `danger`.
- **Ids** are ULIDs minted by the author and never changed. **Refs** are human keys (max 64 chars), **unique across all elements of the plan**, not just places: a zone `ref: "A"` and a place `ref: "A"` collide.
- `layout` and `labelSchema` on a group are **editor metadata only**. The server never generates places; the document must contain every place. They matter later: when an operator presses "regenerate" in the editor, the group's non-`detached` places are re-laid out from them. `plan.py build` writes places that match the generator exactly, so regeneration moves nothing.
- Label schema placeholders: `{row}` is the group label, `{n}` the 1-based running index (from `startIndex`, row-major across a grid), `{col}` the column. `:02` pads, e.g. `{row}-{n:02}` gives `A-01`. Place `ref` and `label` both get the rendered value.

Full field list: `PlanElementData.php`; design rationale: `docs/superpowers/specs/2026-09-10-seating-design.md` §5–§6.

### What the server refuses (HTTP 422, nothing is written)

- `schema` other than `konventix.plan/v1`; a non-integer coordinate; a non-ULID id; a missing `shape`.
- Duplicate ids or duplicate refs.
- A `parentId` that does not exist, a forbidden parent kind, or a cycle.
- A place without a category, with a category of another event, or with a non-`unit` category.
- A polygon with fewer than 3 points.
- **Ids that already exist under another plan or brand.** Every new import needs freshly minted ids, so never import the same file twice and never reuse an exported document as a template without re-minting ids. `plan.py build` mints new ULIDs on every run.

### What the server warns about (saved anyway, but fix it)

- `overlap`: two places in the same zone whose world boxes overlap. Touching edges are fine.
- `outside_zone`: a place not fully inside any zone. Only checked when the plan has at least one zone.

Aim for zero warnings. Picker users see overlaps.

### Sizes to start from (design §5)

LAN place `rect 800x800` (table share, no chair space), chair `rect 500x500`, table `rect 1600x800`, counter `rect 2000x600`. Back-to-back LAN rows are a grid with `rows: 2, rowSpacing: 800`. Plan the walkway between blocks on top of the chair depth on both sides. v1 is designed for at most **2,000 elements** per plan; split very large halls into several plans (one per hall or floor).

## 3. Write the spec

The spec is a JSON tree; `plan.py build` fills in every default the server expects. Example: `examples/hall-spec.json` (one hall, stage, six 2x12 blocks, a rotated premium row, catering counter, pillar, exit label, 154 places).

```jsonc
{
  "categories": { "standard": "<category ULID>", "premium": "<category ULID>" },
  "elements": [
    { "kind": "zone", "ref": "hall", "label": "Halle", "token": "chart-1",
      "x": 500, "y": 500, "w": 30000, "h": 20000,   // or "points": [[x,y],...] for a polygon
      "category": "standard",                       // inherited by everything inside
      "children": [
        { "kind": "fixture", "fixtureType": "stage", "ref": "stage", "label": "Buehne",
          "x": 10000, "y": 0, "w": 10000, "h": 3000 },
        { "kind": "group", "ref": "block-a", "label": "A", "x": 1500, "y": 5000, "rotation": 0,
          "layout": { "type": "grid", "rows": 2, "cols": 12, "spacing": 800, "rowSpacing": 800, "startIndex": 1 },
          "labelSchema": { "row": "{row}", "place": "{row}-{n:02}" },   // the default, may be omitted
          "place": { "w": 800, "h": 800 },                              // the default, may be omitted
          "accessible": ["A-01", "A-13"], "blocked": [], "categoryOverrides": { "A-24": "premium" } },
        { "kind": "group", "ref": "block-p", "label": "P", "x": 28000, "y": 5000, "rotation": 90,
          "category": "premium", "layout": { "type": "linear", "count": 10, "spacing": 1000 },
          "labelSchema": { "place": "{row}{n}" }, "place": { "w": 900, "h": 900 } },
        { "kind": "place", "ref": "VIP-1", "x": 20000, "y": 17000, "w": 800, "h": 800, "category": "premium" },
        { "kind": "fixture", "fixtureType": "pillar", "ref": "pillar-1", "x": 12500, "y": 10000, "radius": 300 },
        { "kind": "annotation", "text": "Notausgang", "x": 28500, "y": 19500, "fontSizeMm": 400 }
      ] }
  ]
}
```

- `category` is a key of `categories` or a category ULID, inherited down the tree and overridable per group, per place, or per label (`categoryOverrides`).
- Use `00000000000000000000000000` (`PlanImportCommand::PLACEHOLDER_CATEGORY`) and any other syntactically valid ULID as a **placeholder** when you do not have the real ids yet, then map on import (section 5). The console upload cannot map, so it needs the real ids.
- A place written as a child of a group is marked `detached`, meaning hand-placed: the generator leaves it alone.
- Rotation turns the whole group about its top-left corner. At `90` the row runs downwards and the places extend to the **left** of `x`, so leave room.
- Model what people need to orient themselves (stage, entrance, catering, exits, pillars), not every chair of the orga area.

## 4. Build, check, preview

```bash
S=.ai/skills/seating-plan-authoring/scripts/plan.py
python3 $S build spec.json -o plan.json --svg plan.svg       # build + check in one go
python3 $S check plan.json --categories event-categories.json # optional: list of the event's category ULIDs
python3 $S svg plan.json -o plan.svg                          # preview any document, e.g. an export
```

`check` prints element and place counts per category, accessible/blocked counts, the world bounds and the canvas size the import will set (bounds rounded up to the next metre plus one metre). It exits `1` on any error. Errors stop the run before the warnings, just as the server stops before warnings on an invariant failure. To look at the preview, `convert plan.svg plan.png` (ImageMagick) works headless; read the PNG.

**Show the preview and the counts to the operator before importing.** "154 places: 144 standard, 10 premium, 2 accessible, 1 blocked" is the sentence they need to check against their quota and floor plan.

Keep `spec.json` with the hand-over. It is the editable source; `plan.json` is a build artefact whose ids change on every build.

## 5. Import

All three paths create a **new draft plan** (`CreatePlan` + `ImportPlan` in one transaction; a refused document leaves no empty plan), grow the canvas to the document, and record version 1 with source `import`. None replaces an existing plan. To change a plan once it exists, edit it in the console editor. If the plan already has bookings, a re-import as a new plan would leave those bookings on the old one.

### a) Token API (preferred for prod; maps categories by slug)

Prod: `https://api.sxlan.de/v1` (stage `https://api.staging.sxlan.de/v1`, dev `https://api.dev.konventix.de/v1`). An operator admin issues the token (`kvx_...`, ADR-0073); it needs the `ManagePlans` capability. Never put a token into a file you commit.

```bash
API=https://api.sxlan.de/v1; H="Authorization: Bearer $KVX_TOKEN"
curl -sH "$H" "$API/brands/sxlan/events?limit=200"                              # find the event id
curl -sH "$H" "$API/brands/sxlan/events/$EVENT/resource-types"                  # categories: id, slug, mode
# body: {"name": "...", "document": <plan.json>, "categoryMap": {"<id in document>": "<category slug>"}}
jq -n --arg name "Halle 1" --slurpfile doc plan.json \
   '{name: $name, document: $doc[0], categoryMap: {"00000000000000000000000000": "standard", "00000000000000000000000001": "premium"}}' > body.json
curl -sH "$H" -H 'Content-Type: application/json' -H "Idempotency-Key: plan-$(date +%s)" \
     -X POST "$API/brands/sxlan/events/$EVENT/plans" --data @body.json            # 201 {data: {id, version, ...}}
curl -sH "$H" "$API/brands/sxlan/plans/$PLAN/document" > imported.json          # read back
```

- `categoryMap` must cover **every** `resourceTypeId` the document uses, and every slug must exist for the event. Otherwise the 422 names the offender. A missing category can be created with `POST .../resource-types` (`mode: "unit"`, `holdMinutes`, `token`, `sortOrder`, `slug`, `name`, `eventId`), but only with the operator's go-ahead, since categories carry quotas and prices elsewhere.
- This endpoint has **no `dryRun`**; `plan.py check` is your dry run.
- The API resolves the event by **ULID**.

### b) Console upload (no category mapping)

`https://admin.sxlan.de/admin/plans` (nav "Seating plans"), button **Import**. Choose brand and event, enter a plan name, attach `plan.json` as "Document (JSON)" (max 2 MB). It needs the `ManagePlans` capability, which the Planner role has. The document must already carry the event's **real category ULIDs**, because there is no mapping step. Validation errors appear in the dialog, keyed `document.elements.<index>.<field>`; the index is the position in `plan.json`'s `elements` array.

### c) `resources:plan-import` (local and dev; maps unknown categories to one)

```bash
vendor/bin/sail artisan resources:plan-import storage/app/plan.json --event=<ULID or slug> \
    --name="Halle 1" --category=<slug or ULID> [--brand=<slug>] [--venue=<id or name>] [--publish]
```

The file path is relative to the project root inside the container. Every `resourceTypeId` the event does not know is remapped to `--category`, or to the event's only `unit` category when there is exactly one; so with two placeholder categories both end up in the same one. Use the API when categories must differ. The prod pods run with a read-only root filesystem, so this path is for local and dev stacks.

## 6. Verify and hand over

- Read the plan back (API `GET .../plans/{plan}/document`, or console export) and run `plan.py check` on it. The counts must equal what you built.
- Open the plan in the console editor and look at it next to the floor plan. Check that no zone, group or place shows a warning.
- **Publishing is the operator's call.** Only published plans reach the seat picker, and publishing makes seats bookable at once. Paths: console "Publish", API `POST /brands/{brand}/plans/{plan}:publish`, or `--publish` on the artisan command. Do it yourself only when explicitly asked.
- Remind the operator that a seat category's quota is set on the registration type by hand (#282). It should equal the bookable count per category: published places that are not blocked.
- Hand-over: spec file, preview PNG, the counts, the plan id, assumed distances, and what is still a placeholder.

## Pitfalls

- Metres or centimetres in the spec: everything is **mm**. A 30 m hall is `30000`.
- Forgetting that children are relative: an absolute world coordinate inside a zone that is itself offset shifts everything.
- `ref` collisions between a zone, a group and a place (`"A"`). Give containers prefixed refs (`block-a`, `hall`).
- Reusing an exported document: its ids exist under the original plan, so the import is refused. Rebuild from the spec.
- A background image (`background.mediaId`) needs an uploaded media id; leave it out and let the operator set it in the editor.
- Changing the geometry of a plan that already has bookings: moving, relabelling or reshaping a place is safe; deleting, recategorising or blocking a booked place is a conflict that releases the seat (design §6.3). That is an operator decision in the editor, never something an import does.
