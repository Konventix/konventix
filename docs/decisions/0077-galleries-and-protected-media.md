# ADR-0077: Galleries and protected media

**Status:** accepted (2026-10-02; design
`docs/superpowers/specs/2026-10-02-gallery-and-interactions-design.md`,
plan `docs/superpowers/plans/2026-10-02-0-19-0-gallery-and-interactions.md`,
#410–#412) — builds on ADR-0004 (modules do not import each other) and
ADR-0076 (interactions and `EventAudience`). It **reverses D-CNT-07 for
galleries**: participant-gated content, which ROADMAP slice 26 asked for.

## Context

Photos from an event are the most personal content a brand publishes: faces
in a crowd, taken at an event only participants attended. Organisers want
some galleries public, some for members, some for the people who were there.
The media library served every item through one cacheable, guessable path,
and a direct object-storage URL, once handed out, worked forever. A
restricted gallery needs the opposite: no URL that outlives the
restriction, and no bytes for a viewer who may not see the gallery.

## Decision

1. **D-GAL-02 Three visibilities, one check.** A gallery is `public`,
   `members` or `event`. `GalleryAccess::canView()` is the only place the
   rule lives; the gallery page, image files, blocks, the event section and
   every interaction ask it. `members` means signed in on the brand's host
   (the `PageVisibility::Members` rule); `event` asks Platform's
   `EventAudience` (D-AUD-01, defined in ADR-0076) and requires an event.
   A draft is visible to nobody there. Every visibility refusal is a 404,
   never a 403, so existence does not leak; so is another brand's id.
2. **D-AUD-01 is referenced, not redefined.** `EventAudience` and its
   contributors are defined in ADR-0076. Gallery relies on its fail-closed
   answer: Registration (a valid registration), Admission (a ticket or an
   admission for the event) and Staffing (an accepted or completed shift
   assignment) each contribute from their own tables; with none bound the
   answer is false.
3. **D-GAL-05 Variants without metadata.** Platform's `ImageRenderer` makes
   two WebP variants through GD: a 360 px square `thumb` and a `large` at
   2048 px on the long edge. Orientation is applied, the capture time is
   read from EXIF first (it drives the default order), and re-encoding
   writes no EXIF, XMP or ICC data, so GPS never reaches a served file.
   `ImageRenderer::MAX_PIXELS` (50 megapixels) is checked from the header
   before anything is decoded, at upload (a 30 MB file can hold a panorama
   that would exhaust the worker's memory in GD) and again in the renderer
   as the last line. Images appear once their variants exist
   (`ProcessGalleryImage`, queued). Originals are kept for organisers only.
4. **D-GAL-04 Uploads.** Organisers only, in the console (community uploads
   are #407). Up to 30 MB, JPEG, PNG or WebP, many files per drag and drop
   with per-file progress. **HEIC is refused** with a clear message,
   detected by extension, type and the `ftyp` brand in the first bytes, so a
   renamed file is caught: the image carries GD only, no libheif. Revisit
   when an operator asks.
5. **D-GAL-06 Protected delivery.** `media_items.access` is `public` or
   `protected`. Gallery images are stored through Platform's
   `ProtectedMedia` under `{brand}/protected/{40 random chars}/…`, a key
   segment nobody was handed. `/media/{id}/{variant}` refuses `protected`
   items, `MediaLibrary::urlFor()` answers null for them and the picker
   excludes them; `public` items are cached for five minutes. A restricted
   gallery's files are delivered only by `GET /gallery/media/{image}/{variant}`,
   which runs `GalleryAccess` per request and answers `Cache-Control:
   private, max-age=300`, never a direct bucket URL. Organisers preview
   variants and fetch the original (`private, no-store`) from the console
   route `admin/galleries/images/{image}/{variant}`, gated by permission and
   the operator's brands; the original needs `gallery.manage-galleries`
   (moderators judge the `large` variant). A published public gallery's
   images are `public` and use the library's cacheable URLs — for their
   variants only: `/media/{id}` without a variant, `urlFor()` and
   `urlsFor()` refuse the original of every item that is not `library`. The
   original and its variants live in two different random segments, so a
   handed-out variant key (a bucket URL on a `public_direct` disk) does not
   lead to the original. Neither the media row nor a response carries the
   uploader's file name; the console download uses Gallery's sanitised one.
6. **Visibility changes re-key.** Each gallery and each image carries a
   `storage_epoch`. Going from published-and-public to anything else bumps
   the gallery's epoch, restricts every image at once (the library stops
   serving it on the next request) and queues `RekeyGalleryMedia`, which
   pages with `lazyById` and moves each image behind the epoch to fresh key
   segments, so URLs handed out while public, including bucket URLs, stop
   working; the console shows "moving" meanwhile. One run handles a bounded
   slice (100 images or 40 seconds) and queues the next while images remain
   behind the gallery's current epoch; runs for one gallery never overlap
   (`WithoutOverlapping`). Moving images into a restricted gallery restricts
   them in the move's transaction; those that leave a public gallery or sit
   behind their old epoch arrive on epoch 0 and the move queues
   `RekeyGalleryMedia` for the target after commit — nothing is re-keyed in
   the web request. The rekey runs before the image's epoch is stamped, so
   a failure leaves it behind the epoch and the next run catches it.
   `ProcessGalleryImage` re-checks the epoch after
   rendering: an image processed while the gallery went restricted ends on
   the new epoch's keys and `protected`, never on the old public ones.

## Consequences

- The chart gets an ingress exception: `ingress.largeUploads` renders a
  second Ingress for the same hosts with the main annotations (HSTS snippet
  included) and `proxy-body-size` 32m, on `/admin/galleries` only. Every
  other path stays at 12m. PHP's `upload_max_filesize` and `post_max_size`
  are 32M, and the image carries the `exif` extension.
- `tests/Unit/ArchitectureTest.php` holds the gallery module to Platform's
  contracts and other modules' events.
- A failed delete can leave orphan files in storage; they are not
  reachable, and there is no sweep yet.
- Galleries are the first participant-gated content. Other modules that
  want the same ask `EventAudience`, not a second read model.
- Competition proofs use the same protected media (0.21.0, #322): stored
  through `ProtectedMedia` as `protected`, read only through Competition's
  own routes, which check the match's sides or the desk's capability per
  request and answer `Cache-Control: private, no-store`.
- Follow-ups: community uploads (#407), reply notifications (#413), tags
  (#414), ZIP download (#415), video (#43).
