# Content — Specification

> Stable document. Describes what this module *is*. Task tracking lives in
> `TODO.md`.

## Purpose

Content owns **editorial publishing**: the things a brand writes, dates,
publishes, and later archives — news posts, announcements, and whatever
further content types a brand needs. LanCore had News, Announcement, and
Publishing as three separate domains repeating the same draft/publish/archive
machinery; Konventix has **one publishing model with multiple content types**
(`docs/architecture/module-map.md`), so adding a type is data and configuration
rather than a fourth copy of the same lifecycle. Comments, likes, reports and their moderation are
Platform's interactions service (ADR-0076); Content registers its entries as
interaction subjects (`Interactions\EntrySubjectType`).

The boundary that matters most: Content owns **time-ordered editorial entries**.
It does **not** own the brand's static pages — those are Platform's block-based
CMS. Content registers block types with Platform (for example a "latest news"
block) rather than reimplementing page composition.

## Owns

- **`ContentEntry`** — one publishing model carrying a content type
  discriminator (news, announcement, and further brand-defined types), a title,
  a slug, a body, and a teaser.
- **Content types** — the configuration that says which types a brand publishes
  and how each behaves (whether it accepts comments, whether it notifies, how
  it is listed).
- **Publication lifecycle** — draft, scheduled, published, unpublished,
  archived — plus the publish window and the scheduling that moves an entry
  through it.
- **Authorship and editorial attribution**, referencing the author by ULID and
  displaying from a read model.
- **Taxonomy** — categories and tags used to organize and filter entries.
- **Optional event association** — an entry may be scoped to a specific event
  by ULID (an announcement about SXLan) or be brand-wide.
- **Comments and moderation** — owned by Platform's interactions service
  since ADR-0076 (posting, premoderation, hiding, reports, likes, the console
  queue at `/admin/moderation`); Content keeps only the per-entry
  comments-enabled switch and audience.
- **Media attached to an entry** — inline images and downloads belonging to
  that entry, until a shared media library exists in Platform (see open
  questions).
- **Block types this module contributes to Platform's page CMS**, so brand
  static pages can embed news listings and announcements.
- **Public listing and detail routes** for a brand's editorial content, and the
  feeds derived from them.

## Does not own

| Nearby concept | Owned by |
|---|---|
| Static brand pages, the block registry, and page composition | **Platform** — Content registers block types with that CMS; it does not build a second one |
| Theming, design tokens, and how an entry is styled | **Platform** (ADR-0008) — Content supplies semantic markup, never palette values |
| Navigation structure and menus | **Platform**'s navigation registry — Content registers its entries there |
| The programme, schedule, sessions, and talks | **Agenda** — a talk description is programme data, not an editorial post |
| Newsletter campaigns, subscriber lists, and sending | **Newsletter** for campaigns, **Messaging** for delivery. Content publishes; it never sends |
| Push or in-app notification of an announcement | **Messaging** — Content emits an event, Messaging decides how it reaches people |
| Chat, activity feeds, and social interaction between participants | **Community** — comments on an editorial entry are Content's, conversation between participants is not. A like on an editorial comment is Content's; Community reacts through the same `(module, entity_type, entity_id)` subject triple (slice 26) |
| Author accounts, profiles, and authentication | **Identity** — Content keeps an author read model (ADR-0004) |
| Editorial permissions granted per brand | Capabilities are declared here; the **roles** that grant them are per-brand data (ADR-0013) |
| Event dates and metadata an entry refers to | **Event** — Content keeps a read model for display |
| Sponsor logos and paid placements | **Sponsoring** |
| Retention rules and deletion of authored content | **Compliance** orchestrates; Content contributes its own `src/Gdpr/` handler for authored entries and comments |

## Public contract (events)

Events are the only way other modules may react to this one (ADR-0004).
Payloads carry ULIDs and scalars — never Eloquent models.

All rows below are **proposed**: no code exists yet, and names are expected to
firm up as the first content types are built.

| Event | Emitted when | Payload |
|---|---|---|
| `ContentEntryPublished` (proposed) | An entry becomes publicly visible, whether immediately or by schedule | `entry_id`, `brand_id`, `content_type`, `slug`, `title`, `author_user_id`, `event_id` (nullable), `published_at` |
| `ContentEntryScheduled` (proposed) | An entry is queued for future publication | `entry_id`, `brand_id`, `content_type`, `scheduled_for` |
| `ContentEntryUpdated` (proposed) | A published entry is edited | `entry_id`, `brand_id`, `updated_by_user_id`, `updated_at` |
| `ContentEntryUnpublished` (proposed) | A published entry is withdrawn from public view | `entry_id`, `brand_id`, `unpublished_by_user_id`, `unpublished_at` |
| `ContentEntryArchived` (proposed) | An entry is retired from listings but kept | `entry_id`, `brand_id`, `archived_at` |
| `AnnouncementPublished` | An entry of an announcement-style type is published — the signal Messaging acts on (its listener landed with ADR-0041 point 8) | `entry_id`, `brand_id`, `event_id` (nullable), `slug` (the entry's public address, `/news/{slug}`), `title`, `urgency`, `audience` (scalar selector), `published_at`, `body` (nullable — the entry's plain text as `/news/{slug}` shows it, only when the editor switched on "send the full text by mail" and the text is not blank; #354), `notification_audience` (`members`/`registered`/`admitted` — whom the notification is for, the last two relative to `event_id`; an announcement without an event cannot choose them; #25, #102) |

**Token API and MCP tools** (#663, ADR-0073, ADR-0096) under
`/v1/brands/{brand}/content/entries` (`routes/api/v1/content.php`): list (no
text), read, create (always a draft), update, and `:publish`, `:unpublish` and
`:archive`, over the console's Actions and finder Queries; seven MCP tools
(`registerMcpTools()`). Create and update are separate calls, not an upsert by
slug (an upsert would make every create `destructive` on MCP); a taken slug is
a 422 on `slug`. Not offered: the announcement test mail, comments, delete (there
is none) and any import.

- **Publishing is silent unless the call sets `notify: true`** (operator decision
  of 2026-11-05; the console's default is the opposite and unchanged). Only a
  JSON `true` mails: absent, `null` and `false` publish silently, a non-boolean is a
  422. `true` on an announcement sends the in-app notice and the mail wave to the
  whole notification audience, once per entry. A scheduled publication stores the
  choice (`notify_on_publish`, shown as `notifyOnPublish`) and keeps it until
  `PublishScheduledEntries` promotes it. A dry run sends and queues nothing.
  A future import endpoint must force `notify=false` in code: `ImportContext`
  does not reach the queued wave.
- Every write leaves a `content.entry-created`, `-updated`, `-scheduled`,
  `-published`, `-unpublished` or `-archived` audit entry (`EntryActionRecorded`,
  after the commit, type and slug only); the publishing two carry `notify` and,
  for a publication, `announced`. The console's writes leave them too.
- Author: a token is no user, so an entry it creates has no author and the audit
  entry names the token; through MCP the person is the author and the actor.

## Consumes

Events from other modules that this module listens to, and the read models it
maintains from them.

| Event | Owning module | Why |
|---|---|---|
| `UserRegistered`, `UserProfileUpdated` | Identity | Maintain the author and commenter read model behind bylines (`Models\Author`, projected by `Listeners\ProjectAuthor`). Display name only — a byline needs a name, not an address, and a read model holding contact data it never shows is a liability with no upside |
| `AccountsMerged` (#285) | Identity | ungated; `Listeners\MoveContentDataOnAccountsMerged` moves `content_entries.author_user_id` to the surviving account inside the merge transaction. It writes this module's primary table directly (design spec Part D4: a merge listener is a data move inside the merge transaction, not a domain action); the closed account's `Author` name projection stays |
| `UserAnonymizationRequested` (proposed) | Compliance | Hand the request to this module's `src/Gdpr/` handler: authored entries and comments need an explicit anonymize-or-remove answer |
| `EventPublished`, `EventUpdated`, `EventArchived` (proposed) | Event | Maintain the event read model for event-scoped entries and stop surfacing content for archived events |
| `BrandCreated` (proposed) | Platform | Seed the brand's default content types and taxonomy |
| `RegistrationConfirmed` (proposed) | Registration | Only if participant-restricted content is built — see open questions; not part of the initial contract |

## Capabilities

Declared in `src/Enums/Permission.php`. Roles that grant them are per-brand
data, not code (ADR-0013).

The catalog covers: creating and editing entries, publishing and unpublishing
(deliberately separate from creating — an author is not automatically an
editor), viewing unpublished and scheduled entries, managing content types and
taxonomy, posting comments, moderating comments, and reacting to comments (no
capability: any signed-in reader who is not the author). Content never
references another module's `Permission` enum.

One default role (ADR-0045), always present: **Content Editor** holds
`ViewEntries` and `ManageEntries`, listed explicitly, and not
`PublishEntries` (D-CNT-10, #135). Publishing stays with Brand Admin, which
holds every brand-grantable capability, and with any role an operator grants it
to. `permissions:sync` narrows a Content Editor that still equals the shipped
default and leaves one an operator saved through the role editor
(`customized_at`) exactly as it is, so a brand whose editors should publish
keeps that by saving the role once.

**Authorization is ADR-0015 throughout (spec 2026-10-05 Part D).** Every write
is an `AuthorizingAction` (with a row rule: the console scope; the scheduled
publish accepts system actors only) reached through `ActionDispatcher`; every
controller read is a `Query`; Content controllers never call `Gate::authorize`
and never query a model. The reader's surfaces (`/news`, the banner feed) read
through `PublicEntriesQuery` under `Capability::Authenticated`, a visitor as
the named `content:public` actor; the audience rule lives in that one builder.
An architecture test in `tests/` enforces it. The remaining modules are listed in #427.

## Activation

**Core tier: always active.** Every brand needs Content and no Pennant feature
gates it: a public brand identity without news or announcements is not a public
identity. The module self-registers routes, policies, listeners, navigation,
block types, and its GDPR handler through `ContentServiceProvider` at boot
(ADR-0003).

Whether a brand allows comments is a per-brand **setting** inside this module,
not a module activation gate — the distinction matters, because a setting has
no bearing on which listeners and routes exist.

Console search (#677, ADR-0099, D-SRC-09): `Search\ContentEntrySearchSource` finds entries by title and slug through `EntriesQuery` (`view-entries`), shows type and state, and links to the editor when the person may manage entries and otherwise to the list filtered to the entry; the body waits for the full-text slice.

## Open questions

1. ~~**Media ownership.** Whether Platform grows a shared media library that
   Content, Sponsoring, and Admission badges all draw on, or each module keeps
   its own attachments. Decide before a second module needs image uploads.~~
   **Settled by ADR-0035 (decision log Round 6, D-CNT-05):** a Platform-owned,
   brand-scoped media library. Content references media by ULID instead of
   keeping its own attachments.
2. ~~**Localization.** Whether entries carry translations (DACH brands may
   want German and English) and, if so, whether that is a Content concern or
   a platform-wide translation layer.~~ **Decision log Round 6 (D-CNT-06):**
   single locale per brand at release. A translation layer is a post-release
   platform decision.
3. ~~**Audience restriction.** Whether an entry can be visible only to
   confirmed participants. That would make Content depend on registration
   state, which the current boundary avoids — decide deliberately rather than
   by accident.~~ **Decision log Round 6 (D-CNT-07):** entries are public or
   login-required at release; participant-gating is deferred, deliberately —
   it would couple Content to Registration state.
4. ~~**Announcement urgency and delivery.** How much Content declares about
   how an announcement should reach people versus how much Messaging decides
   from its own rules.~~ **Decision log Round 7 (D-CNT-08):** Content declares
   intent only — urgency (`normal`/`urgent`) and audience
   (`everyone`/`logged-in`) on `AnnouncementPublished`, and since #25/#102
   the notification audience (`members`/`registered`/`admitted`, relative to
   the entry's event — a set named by intent, which never gates reading);
   Messaging alone maps intent to channels and timing (urgent bypasses
   digests and quiet hours) and resolves the set.
5. ~~**Revisions.** Whether published entries keep an edit history, and
   whether editors need diff and rollback.~~ **Decision log Round 7
   (D-CNT-09):** no revision history at release; the audit trail records who
   published what when.
6. ~~**Comment identity.** Whether comments require an account or allow
   pseudonymous posting, which changes both the moderation and the GDPR
   story.~~ **Decision log Round 7 (D-BATCH-7):** comments require an
   account; no pseudonymous posting.
7. **Block type surface.** Which block types Content contributes to Platform's
   page CMS at release, and how a block declares its data contract to the page
   editor.
