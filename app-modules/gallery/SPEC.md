# Gallery — Specification

> Stable document. Describes what this module *is*. Task tracking lives in
> `TODO.md`. Design: ADR-0077.

## Purpose

Gallery keeps a brand's photo galleries: albums of images, optionally tied to
an event, with a visibility (public, members, event participants) and a
comment mode. Images live in Platform's protected media store, so a
restricted gallery's files are never reachable by a public URL.

## Owns

- **Gallery** (`galleries`) — name, slug (unique per brand), description,
  cover (one of its own images), visibility, comment mode, draft/published
  state, and a `storage_epoch` counting visibility changes that move files.
- **GalleryImage** (`gallery_images`) — a Platform media ULID, the original
  file name, a `sort_key` (hand order `m########`, else capture time, undated
  last), caption, alt text, processing state and its own `storage_epoch`.
- **Event read model** (`gallery_event_summaries`) — name, slug, zone and
  window of the brand's events, projected from Event's contract events.

## Does not own

- Media storage, variants and delivery (Platform: `ProtectedMedia`).
- Comments and reactions (Platform's interactions service).
- Events and event membership (Event, Platform's `EventAudience`).

- **Gallery blocks and the event section** — "Galleries" and "Gallery slider"
  blocks and the `event.landing.after` slot (order 80) listing an ended
  event's galleries, each asking `GalleryAccess` / `VisibleGalleries`.
- **The gallery image interactions subject** — registered with Platform's
  interactions service (ADR-0076); the gallery's visibility decides who
  reads and writes.

## Contracts used

Platform's `EventAudience` (D-AUD-01, ADR-0076), `ProtectedMedia` and
`ImageRenderer` (ADR-0077), and the interactions `SubjectType` (ADR-0076).
`tests/Unit/ArchitectureTest.php` holds the module to Platform and other
modules' events.

## Public contract (events)

None yet.

## Consumes

| Event | Owning module | Why |
|---|---|---|
| `EventCreated`, `EventDetailsUpdated`, `EventRescheduled` | Event | The event read model |

## Dashboard

`gallery.uploads` (community zone, `GalleryImagesQuery`, capability `gallery.manage-galleries`): uploaded images per bucket and brand, on Platform's shared count-trend card.

## Capabilities

Declared in `src/Enums/Permission.php`: `gallery.manage-galleries`. Default
role: Gallery Editor.

**Authorization is ADR-0015 throughout (spec 2026-10-05 Part D).** Every write
is an `AuthorizingAction` (with a row rule: the console scope plus the module
switched on for the brand) reached through `ActionDispatcher`; every
controller read is a `Query`, the protected-media route included. The public
pages and the media route read through `ViewableGalleriesQuery` /
`ViewableImagesQuery` under `Capability::Authenticated` — a visitor as the
named `gallery:public` actor — with the audience rule (D-GAL-02) in one builder
shared with the blocks and the hub; a refusal is an absent row, answered 404.
Moderation removes a reported image through `RemoveGalleryImages` as the named
`gallery:moderation` actor. An architecture test in `tests/` enforces it. The remaining modules are listed in #427.

Console search (#677): `Search\GallerySearchSource` finds galleries by name through `GalleriesQuery` (`gallery.manage-galleries`, which also opens the edit page it links to); with an event picked only that event's galleries are found.

## Activation

Pennant feature `gallery`. Off: no gallery routes, navigation or blocks; the
event read model keeps projecting.

## Open questions

None. Follow-ups (not in 0.19.0): community uploads (#407), reply
notifications (#413), tags and people tagging (#414), ZIP download (#415),
video in galleries (#43).
