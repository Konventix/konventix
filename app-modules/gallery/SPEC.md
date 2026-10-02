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

## Public contract (events)

None yet.

## Consumes

| Event | Owning module | Why |
|---|---|---|
| `EventCreated`, `EventDetailsUpdated`, `EventRescheduled` | Event | The event read model |

## Capabilities

Declared in `src/Enums/Permission.php`: `gallery.manage-galleries`. Default
role: Gallery Editor.

## Activation

Pennant feature `gallery`. Off: no gallery routes, navigation or blocks; the
event read model keeps projecting.

## Open questions

None.
