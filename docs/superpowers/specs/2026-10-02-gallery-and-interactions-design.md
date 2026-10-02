# Galleries and interactions as a platform service — design

Date: 2026-10-02 · Release 0.19.0 (milestone 85) · Issues #408 (interactions service), #409 (migration + one moderation queue), #410 (gallery module), #411 (gallery pages), #412 (blocks + event page) · Supersedes #44 (ROADMAP slice 26, gallery half) · Follow-ups #407 (community uploads), #413 (reply notifications), #414 (tags/people), #415 (ZIP download) · Modules: Platform (interactions, `EventAudience`, protected media), new `gallery`, Community, Content, Registration, Staffing · New ADRs 0076 and 0077

## 1. Goal

Brands publish event photos as galleries: a gallery page in the style of pr0gramm (dense thumbnail grid, the picked image expands inline under its row, comments under the image), two page-builder blocks (several galleries as previews; one gallery as a slider) and a gallery section on past events' pages. Visitors like images and comments, reply to comments and report content.

Comments, likes and reports exist today twice (Content's news comments, Community's profile comments) and a third time for shoutbox reports. 0.19.0 builds them **once, as a Platform service**, moves every existing use onto it and gives the console **one moderation queue**. The gallery is the first new consumer.

## 2. Decisions

| ID | Decision |
|---|---|
| D-INT-01 | **Interactions are a Platform service.** Platform owns comments, reactions and reports, keyed by a subject triple `(module, subject_type, subject_id)`. Modules never build their own comment, like or report tables again. |
| D-INT-02 | **Modules describe subjects, Platform enforces.** A module registers a `SubjectType` per kind of thing that can be commented, liked or reported (gallery image, profile, news entry, shoutbox message). Platform asks it whether a person may view / comment / react / report, which comment mode applies, and what the subject is called and where it lives. Platform imports no module (ADR-0004). |
| D-INT-03 | **Comments:** one reply level (a reply to a reply attaches to the same thread root), states `visible`, `pending`, `hidden`, `removed`, body ≤ 2000 characters, plain text with links rendered safely. |
| D-INT-04 | **Reactions are likes only:** one per person and subject, on subjects and on comments; counts are recomputed, never incremented. |
| D-INT-05 | **Comment mode per subject:** `off`, `open` (visible at once), `premoderated` (visible after approval). The subject type answers it; galleries store it per gallery, news entries keep their existing setting. |
| D-INT-06 | **Reports:** any subject or comment, at most once per person and target, with a reason (`spam`, `abuse`, `personal_rights`, `illegal`, `other`) and optional note; resolved as `upheld` or `dismissed` with an action taken. |
| D-INT-07 | **One moderation queue** in the console for all modules: reported targets and pending comments. It replaces Content's comment moderation page and the shoutbox report list; shoutbox room tools (lock room, mute) stay on the shoutbox page. |
| D-INT-08 | **Permission:** Platform `platform.moderate-interactions` replaces `content.moderate-comments` and the report part of `community.moderate-community`; a migration grants it to every role that held either. |
| D-INT-09 | **Data migration, not a reset:** existing profile comments/likes, news comments/likes/reports and shoutbox reports move into the new tables; the old tables are dropped. A part whose migration is disproportionate may be discarded (no production instance exists yet) and is then named in the release notes. |
| D-AUD-01 | **"Event users" is a Platform contract** `EventAudience::includes(userId, eventId)`: true for a valid registration or a ticket (Registration) or an accepted shift assignment (Staffing). Contributors are tagged bindings; with none bound it answers false (fail closed). No second participation read model. |
| D-GAL-01 | **New module `gallery`.** A gallery belongs to one brand, has name, slug, short description, optional event, optional cover image (fallback: first image), visibility, comment mode and state `draft`/`published`. |
| D-GAL-02 | **Visibility:** `public`, `members` (signed-in users of the brand), `event` (users of the gallery's event per D-AUD-01; requires an event). The same check guards the gallery page, image URLs, image files, blocks, the event section and every interaction. Refusal is a 404. |
| D-GAL-03 | **Uploads by the organisers only** (console). Community uploads are #407. |
| D-GAL-04 | **Bulk upload:** drag & drop of many files into a gallery, per-file progress and retry; up to 30 MB per image; JPEG, PNG, WebP; HEIC converted to JPEG when the image library in the container supports it, refused with a clear message otherwise. |
| D-GAL-05 | **Variants without metadata:** square grid thumbnail, large view (long edge 2048 px), original kept for organisers only. EXIF (including GPS) is stripped from every served variant; the capture time is read first and drives the default order. An image appears publicly once its variants exist. |
| D-GAL-06 | **Protected delivery:** images of public galleries use the normal cacheable media path; images of `members`/`event` galleries are served only through a gallery route that checks visibility per request (`Cache-Control: private`), never via a direct object-storage URL. Changing a gallery from public to restricted moves its variants to new keys, so URLs handed out while public stop working. |
| D-GAL-07 | **Gallery page in pr0gramm style** (layout and interaction only; colours and type come from the brand theme). |
| D-GAL-08 | **Blocks:** "Galleries" (several galleries as previews) and "Gallery slider" (one gallery; dot bar with at most 10 dots in a sliding window plus first/last arrows). Invisible galleries drop out silently; a block with nothing visible renders nothing. |

## 3. Platform interactions service (#408)

### Data

| Table | Columns (beyond ULID id, timestamps) |
|---|---|
| `interaction_comments` | `brand_id`, `module`, `subject_type`, `subject_id`, `parent_id` (nullable, thread root), `author_user_id` (nullable after account deletion), `body`, `state`, `reaction_count`, `report_count`, `moderated_by_user_id`, `moderated_at` |
| `interaction_reactions` | `brand_id`, `user_id`, `target_kind` (`subject` / `comment`), `module`, `subject_type`, `subject_id` (for a comment: `platform`/`comment`/comment id); unique `(user_id, module, subject_type, subject_id)` |
| `interaction_reports` | `brand_id`, `reporter_user_id`, `module`, `subject_type`, `subject_id`, `reason`, `note`, `state` (`open`/`upheld`/`dismissed`), `resolution` (`hidden`, `removed`, `subject_removed`, `none`), `resolved_by_user_id`, `resolved_at`; unique `(reporter_user_id, module, subject_type, subject_id)` |
| `interaction_subject_counters` | `module`, `subject_type`, `subject_id`, `reaction_count`, `comment_count` (visible only), `open_report_count`, kept by the actions so lists sort and render without aggregates |

All rows are brand-scoped (`BelongsToBrand`, ADR-0010). Comments on comments are reactions/reports with `subject_type = comment` inside module `platform`.

### Subject types

```php
interface SubjectType
{
    public function module(): string;                 // 'gallery'
    public function type(): string;                   // 'image'
    public function exists(string $id): bool;
    public function canView(?Authenticatable $user, string $id): bool;
    public function canInteract(Authenticatable $user, string $id): bool;   // comment, like, report
    public function commentMode(string $id): CommentMode;                    // Off | Open | Premoderated
    public function describe(string $id): SubjectDescription;              // label, url, thumbnail url (nullable), event id (nullable)
    public function removeSubject(string $id, string $reason): void;       // moderation "remove the image/message"
}
```

Registered via a new `ModuleServiceProvider::registerSubjectTypes()` hook into `SubjectTypeRegistry`. Unknown or inactive (module gate) subject types answer 404 on every endpoint.

### Actions (Platform)

`PostComment`, `DeleteOwnComment`, `React`, `Unreact`, `Report`, `ApproveComment`, `HideComment`, `RemoveComment`, `ResolveReport`. Each checks the subject type, writes the audit trail, recounts, and dispatches `CommentPosted`, `CommentModerated`, `ReactionChanged`, `ReportFiled`, `ReportResolved` (payload: ids and subject triple only).

### HTTP

One set of web routes under `/interactions/{module}/{type}/{id}/…` (comments index with cursor pagination, post, reply, react, unreact, report) and `/interactions/comments/{comment}/…` (delete, react, report). Rate limiters: `interactions-comment` 10/min, `interactions-react` 60/min, `interactions-report` 10/hour, per user. Guests can read where `canView` allows; every write needs auth and `canInteract`.

### Vue (host `resources/js/components/interactions/`)

`CommentThread` (thread roots with one reply level, load more, composer, pending notice for premoderated subjects), `LikeButton` (optimistic, count, `aria-pressed`), `ReportDialog` (reason + note, `ui/dialog`). Pure logic (thread assembly, optimistic count) in `resources/js/lib/interactions/*.ts` with Vitest.

### GDPR

Platform exporter: own comments, reactions, reports. Account deletion: comments keep their text with author null and render as "deleted account"; reactions and reports are deleted (counts recomputed).

### EventAudience (D-AUD-01)

`Platform\Audience\EventAudience` with `includes(string $userId, string $eventId): bool` and `eventIdsFor(string $userId, string $brandId): list<string>` (for list filtering). Registration binds a contributor reading its own registrations/tickets; Staffing binds one reading accepted assignments. Memoised per request.

## 4. Migration and moderation (#409)

| Source | Target |
|---|---|
| `community_comments` (profile comments) | `interaction_comments`, module `community`, type `profile`; Community registers `ProfileSubjectType` (view rules from ADR-0052 profile visibility) |
| `community_reactions` | `interaction_reactions` |
| `content_comments` (+ states, `report_count`) | `interaction_comments`, module `content`, type `entry`; state map pending→pending, approved→visible, rejected→removed, hidden→hidden |
| `content_reactions` | `interaction_reactions` |
| content comment reports (reporter known) | `interaction_reports`; reports without reporter rows are discarded (D-INT-09) |
| `message_reports` (shoutbox) | `interaction_reports`, module `community`, type `message`; Community registers `ShoutboxMessageSubjectType` |

One idempotent data migration per source inside the owning module, run in order after the Platform schema; counts compared before/after and logged; then the old tables are dropped in a following migration. Content, Community and the shoutbox switch their pages to the new components and endpoints. The console's moderation queue (`/admin/moderation`, selection class brand-bound with event filter) lists open reports and pending comments with source, subject preview (via `describe()`), reason, reporter count, age; actions approve, hide, remove, remove subject, dismiss/uphold. Old moderation pages redirect there.

## 5. Gallery module (#410)

### Data

`galleries`: `brand_id`, `event_id` (nullable, plain ULID, no FK), `name`, `slug` (unique per brand), `description` (≤ 500), `cover_media_id` (nullable), `visibility`, `comment_mode`, `state`, `published_at`, `storage_epoch` (int, bumped by D-GAL-06 key moves).
`gallery_images`: `gallery_id` (FK, cascade), `media_item_id`, `position`, `caption` (≤ 300), `alt_text` override, `captured_at`, `processing_state` (`pending`/`ready`/`failed`).

Media rows live in the Platform media library (ADR-0035) with usage rows `('gallery', 'image', id)`; deleting a gallery releases usages.

### Upload and processing

Console uploads go to a gallery endpoint that stores the original on the brand's disk under a gallery prefix, creates the `media_items` row (gallery originals are excluded from the general media picker) and queues `ProcessGalleryImage`: read capture time, strip metadata, render `thumb` (square, 360 px) and `large` (2048 px) as JPEG/WebP, mark ready. The 30 MB ceiling applies to this endpoint only; the chart raises the ingress body limit for it.

### Delivery

`GET /gallery/media/{image}/{variant}` resolves the image, checks the gallery's visibility for the viewer (D-GAL-02), and streams from the disk (`private`, `max-age=300`). Public galleries hand out the normal media URL instead. `ChangeGalleryVisibility` from public to restricted bumps `storage_epoch` and moves the variants to keys containing the new epoch (queued, gallery shows a "moving" state until done).

### Console

`/admin/galleries` (DataTable: name, event, visibility, state, images, open reports), create/edit page: master data, cover, comment mode, publish (blocked while no image is ready), image area (drop zone, per-file progress, sort by drag, multi-select remove/move, caption and alt text, processing state). Permission `gallery.manage-galleries`; default role "Gallery editor". Selection class brand-bound with event filter.

## 6. Public pages (#411)

- `/gallery`: galleries the viewer may see, newest first, tiles (cover, name, event, image count). Navigation entry in `AREA_BRAND`.
- `/gallery/{slug}`: header (name, description, event link), dense square grid with like counts, cursor-paginated (infinite scroll with a real "load more" button).
- `/gallery/{slug}/{image}`: same page, server-rendered with that image expanded. Expanding inserts a full-width panel after the clicked image's row: large image, previous/next, like, report, caption, then `CommentThread` (if the comment mode is not `off`). URL updates via history; back closes. Keys: ←/→ and A/D navigate, Esc closes. Below `md` the panel becomes a full-screen view with swipe; comments below.
- Open Graph tags for the gallery and the image (large variant, public galleries only).
- Accessibility (ADR-0055): alt texts (media alt → caption → "Image n of m"), focus moves into the panel and back to the thumbnail, live region announces "Image 12 of 340".

Pure logic in `app-modules/gallery/resources/js/lib/`: `gridRow.ts` (row of an index for a column count), `galleryNav.ts` (keyboard and boundaries).

## 7. Blocks and event page (#412)

- **Galleries block** (`gallery.galleries`): data `{ mode: 'pick' | 'latest', galleryIds: string[], latest: int (1–12), event?: string }`; renders cover, name and a strip of the first five thumbnails per gallery, links to the gallery page.
- **Gallery slider block** (`gallery.slider`): data `{ galleryId, autoplay: bool, intervalSeconds (3–20), showCaptions: bool, showGalleryLink: bool }`; large image, previous/next, a dot bar of at most 10 dots: the window slides so the active dot stays inside, with first/last arrows at both ends. Autoplay pauses on hover/focus and has a pause button. Keyboard and swipe. Logic in `lib/dotWindow.ts` (pure, tested: window for n ≤ 10, n > 10 at start/middle/end, jumps).
- Both resolve server-side (`ResolvesBlockProps`) for the viewer and use the delivery URLs of section 5.
- **Event page:** an `event.landing.after` slot shows the event's visible galleries once the event has ended; nothing when there are none.

## 8. ADRs

- **ADR-0076 Interactions are a platform service:** D-INT-01…09, the subject type contract, why one moderation queue.
- **ADR-0077 Galleries and protected media:** D-GAL-02, D-GAL-04, D-GAL-05, D-GAL-06 (D-AUD-01 lives in ADR-0076); reverses D-CNT-07 for galleries (participant-gated content), as ROADMAP slice 26 requires.

## 9. Tests and acceptance

- Visibility matrix: three visibilities × guest, brand member, event registrant, ticket holder, crew, other brand's user → page, image URL, file, block, event section, every interaction endpoint; refusals are 404.
- Protected delivery: restricted image never gets a direct URL; visibility change moves keys and old URLs 404.
- Upload: 30 MB accepted, larger refused; HEIC converted or refused clearly; EXIF/GPS absent from variants; capture time ordering.
- Interactions: comment modes, reply depth folding, rate limits, double report refused, moderation actions and counters, subject type unknown/inactive → 404.
- Migration: seeded old data of every source migrates with matching counts; idempotent re-run; old pages redirect.
- GDPR export and deletion for interactions.
- Architecture: Platform imports no module; modules reach interactions only through Platform; gallery imports no other module.
- Vitest: `dotWindow`, `gridRow`, `galleryNav`, thread assembly.
- SSR: a direct image URL renders the expanded panel.

## 10. Order of work

1. #408 Platform interactions + `EventAudience`
2. #409 Migrations (Community, Content, shoutbox) and the moderation queue
3. #410 Gallery model, upload, protected delivery, console
4. #411 Gallery pages
5. #412 Blocks and event section

Release 0.19.0 lockstep with the chart (ingress body limit for the upload route; image library with HEIC support in the image if available), rollout to dev and staging.

## 11. Out of scope

Community uploads (#407), reply notifications (#413), tags and people tagging (#414), ZIP download (#415), video in galleries (#43).
