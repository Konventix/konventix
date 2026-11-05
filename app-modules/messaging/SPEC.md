# Messaging — Specification

> Stable document. Describes what this module *is*. Task tracking lives in
> `TODO.md`.

## Purpose

Messaging owns the way the platform talks to people: a channel abstraction over
mail, push and in-app notification, the templates rendered per brand, and the
delivery log kept as infrastructure. It absorbs LanCore's Notification and
EmailLog domains. Messaging is deliberately a kernel *service*, not a domain
holding opinions: a module hands it a recipient ULID, a template key and a typed
payload, and gets delivery semantics in return. Nothing about *why* a message is
sent lives here — the module that owns the process decides that. One opinion it
does hold, settled in the decision log Round 6 gate review (D-MSG-03, user
override): **coalescing is Messaging's job.** Modules still send per-change,
exactly as before, but Messaging owns digest windows and quiet hours as
infrastructure and may hold and merge sends rather than dispatching each one
immediately — "thin service" describes what triggers a send, not what happens
between acceptance and delivery.

Using Messaging is not a cross-module coupling in the ADR-0004 sense. No Eloquent
model and no domain state crosses the boundary; the interface is a contract over
scalars and ULIDs, which is exactly what the rule asks for.

The send API lives in `Konventix\Messaging\Sending` (since 0.27.0; it sat in
`Actions` before ADR-0015 reached this module): `SendMessage::handle(SendMessageRequest)`
and its readers `MessageAlreadyLogged`, `ResolveBrandTimezone` (also bound as
Platform's `BrandTimezones`), `SummariseMailWave` and `SendAnnouncementTestMail`.
They are services every module calls, not operations performed for an actor, so
they are not authorizing Actions; the console and participant operations stay in
`Actions`.

## Owns

- **Channel abstraction**: a `MessageChannel` driver contract with mail,
  in-app and web push implementations behind one `ChannelMap`. Channel
  selection, fallback between channels, and per-brand sender identity — from
  address, reply-to, footer, signing domain. Web push (ADR-0041 point 7,
  D-MSG-02) uses one VAPID key pair per deployment, per-device subscription
  rows keyed (recipient, endpoint) pruned when the push service reports them
  gone, and a typed payload (title, body, URL, tag) rendered by the static
  `push-sw.js` worker — never a free-form array.
- **Topics and preferences** (ADR-0041, D-MSG-05/06): modules declare topics at
  boot (key, label, default channels, `suppressible`, `digestable`, `audience`)
  in the `TopicRegistry`, exactly as they declare templates. A send names its
  topic; `SendMessage` fans out one envelope per default channel intersected
  with the recipient's stored preferences. Preference rows live *here* — the
  module that applies the rule stores it, so an unsubscribe has no consistency
  window. The preference page (`settings/notifications`) renders from the
  registry: a new notification kind is one declaration, no migration, no
  settings-page edit. `audience` (`TopicAudience::Participant`, the default,
  or `Operator`) says which inbox the topic's in-app rows belong to — the
  brand host's participant inbox or the console bell on the operator's admin
  host (`Inbox\InboxScope`) — and the preference page offers an operator topic
  only to an account holding `platform.access-admin` on the operator's team
  (`Topics\VisibleTopics`). `commerce.operations` is the first operator topic.
  `Topic::$optInChannels` (#413) are channels the topic offers but delivers on
  only for a recipient whose preference row says `enabled = true` (the page
  shows them off until then; no row, no log row); `Topic::$immediateChannels`
  exempt a channel from a digestable topic's digest window.
  `interactions.replies` (in-app default, mail opt-in, digestable mail) is the
  first topic using both.
  `commerce.coupons` (#440: in-app + mail default, push opt-in) is the
  first topic whose mail advertises; its opt-out is the same footer link to
  the preference page every topic mail carries — no one-click endpoint, no
  `List-Unsubscribe` header (operator ruling 2026-10-08, coupons spec
  D-CPN-13).
- **Digest windows and quiet hours** (ADR-0041 point 5): a digestable topic's
  send is written `held` — visible in the log, never dropped — with a
  `hold_until` at the end of its 30-minute window per (recipient, channel);
  quiet hours (22:00–08:00 in the recipient's timezone, the brand's Messaging
  settings then the application timezone as fallbacks) push it to 08:00. The
  `messaging:flush-held` sweep (every minute) sends one due hold as itself and
  coalesces several into one `messaging.digest` message listing each item's
  rendered subject, linked to that member's own payload `url` where it had
  one (`Data\DigestItemData`, Round 4 Task 27 / D-MSG-11 — a digested
  announcement keeps the `/news/{slug}` link the urgent path carries; the
  digest itself has no single `url`, so an in-app digest row's action URL
  stays null); member rows keep `digest_message_id` so "did they get it"
  stays answerable. `urgent` bypasses both.
- **Mail quota** (bugfix round 2026-09-21, Task 14): how much mail one
  SMTP account may send per hour and per day before the provider refuses
  it — netcup's webhosting, which the default transport sits behind,
  allows 100 recipients an hour and 500 a day (`config/messaging.php`,
  `MAIL_QUOTA_PER_HOUR` / `MAIL_QUOTA_PER_DAY`). `Mail\MailQuota` counts
  mail the transport accepted per budget and window in cache counters
  (`h:<YmdH>` in UTC, `d:<Ymd>` in the budget's own timezone), and
  `SendMessage` holds a non-urgent mail envelope that would
  cross either limit — `held`, `hold_reason = mail_quota`, `hold_until` at
  the start of the next free window — beside the digest hold; the
  `messaging:flush-held` sweep releases quota holds as themselves, never
  coalesced, and re-checks the quota as it releases any mail so an
  exhausted window re-holds instead of bursting. A brand with its own
  transport has its own budget (overridable on its settings row) and with
  it its own midnight, its mail-settings timezone; brands on the
  application's default mailer share one budget, whose day is a UTC day
  (Round 4 Task 24, D-MSG-10) — one mailbox account, one day, so brands in
  different zones cannot count overlapping days against it. In-app and
  push never wait; `urgent` bypasses the hold but still counts — except for
  a `bulk` send (`SendMessageRequest::$bulk`, #354, stored on the row), one
  mail of a fan-out such as an announcement's wave: it waits for the
  quota even when urgent, and may use only `bulk_share` of each window
  (`MAIL_QUOTA_BULK_SHARE`, default 0.7, clamped to 0.1..1.0; limits
  floored, never below one), so transactional mail keeps the rest of the
  budget (operator decision 2026-09-24). A bulk mail is never queued at
  accept time: `SendMessage` writes it `held` under `mail_quota`, due at
  once (unless the digest window holds it anyway), and the every-minute
  flush sweep paces it — the counter only moves once a worker has sent a
  mail, so an accept-time check would read the same empty counter for a
  whole wave, while the sweep reserves its own releases per run, starting
  each budget's tally at the mail still `queued` from earlier runs
  (`MailQuota::inFlight()`, rows touched within two hours) so a slow or
  backing-off transport does not let the next run release more. The sweep
  checks a bulk row against the share, and a digest that coalesces a bulk
  row is bulk too. Observed as
  `mail_quota_held_total`, `mail_quota_used` and `mail_quota_limit` (per
  brand and window, every brand on every scrape) and the
  `KonventixMailQuotaExhausted` alert (ADR-0059).
- **Templates**: template keys registered by the owning module at boot,
  per-brand overrides, localisation per recipient locale, and rendering against
  a typed payload rather than a free-form array (ADR-0009,
  lessons-from-lancore #11). `TemplateRenderer::render()`/`renderString()`
  run both `Blade::render()` calls inside `Locales::within($locale, …)`
  (ADR-0068 §5–6, #338): a template body may call `__()` on a payload field a
  producer module filled in with the English catalog sentence rather than the
  translated one (`{{ __($detail) }}`), and that call resolves in the
  envelope's own locale, never the worker's ambient one left over from an
  unrelated job. Every registered `MessageTemplate` carries a
  `sample` — a realistic payload for its variables — used for nothing but
  the template editor below; a real send always renders against the caller's
  own typed payload.
  **The template editor** (ADR-0048 decisions 4 and 6, Task 8,
  `/admin/messages/templates`, gated `ManageMessageTemplates`): an index of
  every registered key with an override badge per locale for the console's
  selected brand, and an edit screen with the module default and the
  brand's own rewrite side by side per locale (locale tabs), a debounced
  live preview (`renderString()` + `MailLayout::wrap()` against the
  template's `sample`, sandboxed `<iframe srcdoc>`), and a reset back to
  the default. An override is raw Blade, and Blade is PHP — `Templates\
  TemplateOverrideGuard` allow-lists what one may contain: plain text, a
  `{{ $field }}` / `{{ $field ?? 'literal' }}` echo of a payload field
  (`$field['key']` indexing allowed), and `@if`/`@elseif`/`@unless`/
  `@isset`/`@empty`/`@foreach` gated on a payload field with at most one
  scalar comparison — nothing else, including every other directive by
  name (`@php`, `@include`, `@inject`, `@component`, `@livewire`, …), a
  raw `<?php ?>` tag, and unescaped `{!! !!}` output. `manage-message-
  templates` is a brand-operator capability, not a superuser one, and the
  preview endpoint executes a draft that was never saved — a deny-list of
  "bad words" cannot close that off, so this is an allow-list instead, run
  on subject and body before anything else, on both save
  (`Actions\SaveTemplateOverride`) and preview
  (`TemplateAdminController::preview()`). Only once both pass does saving
  validate the Blade actually compiles, by rendering the sample — a
  compile error becomes a validation error on `body`, never a 500 —
  before writing the row (`(brand_id, template_key, locale)`, either
  field individually nullable and falling back to the default). The
  brand a save or preview acts on is always the console's own selection
  (`ConsoleSelection`, session, server-side) — neither request carries a
  `brandId`, since a client-named one would let any holder of the
  capability write into a brand nobody handed them the selection for.
  **Send test mail to me**
  (`Actions\SendTestMail`, template `messaging.test-mail`): a "How your
  mail looks" card on the mail-settings edit page shows the resolved
  `BrandMailIdentityData` (logo, accent colour, seller line, imprint/
  privacy links) and a button that sends that render to the signed-in
  operator's own account email — never a domain event, and gated
  `ManageSenderIdentity` since it is a mail-settings action, not a
  template-editor one.
- **Branded layout and mail identity** (ADR-0048 point 4): every mail
  `MailChannel` sends is wrapped in one layout (`resources/views/layouts/
  branded.blade.php`, table-based, inline CSS, 600 px) before it reaches
  `TemplatedMail` — a template author writes only the body. The layout shows
  the brand's logo (or its name as text, when it has none) on its accent
  colour, the rendered body, and a footer with the operator's legal line,
  imprint/privacy links, and — only for a template sent with a topic — a
  link to manage notification preferences; contractual/legal mail (no
  topic) carries none, since only the suppression list applies to it. A
  generated plain-text alternative rides beside the HTML part (subject,
  the body with `<p>`/`<br>` turned into line breaks and every other tag
  stripped, then the same footer lines). A sender may name a **hero
  picture** (`SendMessageRequest::$heroImageUrl` / `$heroImageAlt`, #292 —
  an event's banner, already an absolute URL): the layout prints it as one
  full-width row between the header and the body, and prints nothing
  without one. It is decoration — the text part never mentions it, and a
  held or resent copy, rebuilt from the log, goes without.
  **Strict clients** (#629, D-MSG-12): the layout wears plain `#rrggbb`
  only. The theme's tokens are CSS Color 4 strings (`hsl(0 0% 9%)`) that
  Outlook's Word engine and several webmail sanitizers drop — and a header
  that loses its background turns white under white text — so
  `Mail\MailColor::hex()` converts what the theme validator lets into
  storage (hex, `rgb()`/`rgba()`, `hsl()`/`hsla()`, commas or spaces, a `deg`
  hue unit; alpha ignored) and the resolver hands the layout the result. The
  header pair is all or nothing: if either colour does not parse, both fall
  back to the catalogue's accent pair (and a warning is logged). Each
  coloured box repeats its background as a `bgcolor` attribute for engines
  that ignore the style. The layout is light-only: `color-scheme` and
  `supported-color-schemes` are `light` metas, there is no `<style>` block,
  and a client's automatic dark mode is asked to leave it alone. Links in
  the body copy that carry no `style` of their own get `#1d4ed8`, underlined
  (`MailLayout`; the text part is derived from the unstyled body).
  The identity is a read model (`Data\BrandMailIdentityData`) resolved
  fresh per send from the envelope's own `brandId` by
  `Branding\BrandMailIdentityResolver` — never a singleton holding a brand
  (Octane): logo and alt text from Platform's `BrandIdentityResolver`,
  accent colour from the brand's default theme (`accent`/`on-accent`, D-THM-10),
  as `#rrggbb`, with the theme catalogue's defaults as fallback, the legal line from
  `OperatorSettings::sellerForBrand()` (a brand with no operator degrades to
  the brand name rather than failing the send), and the imprint/privacy
  links from Platform's `Footer\FooterLinks` service — a plain read service,
  not the `FooterLink` model, which stays off Messaging's cross-module
  allow-list. The preferences link resolves against `notification-
  preferences.edit` when that route exists and the send names a topic,
  absolute against the brand's own host where `BrandUrl` can resolve one
  (a queue job has no request to derive it from); it is left off entirely
  once no such route exists yet.
  `SendMessage` dispatches `SendQueuedMessage` with `->afterCommit()`: a
  send accepted inside the caller's own transaction (an order placed, a
  registration confirmed) only actually reaches the queue once that
  transaction commits, so a rollback sends no mail for a change that never
  happened.
- **In-app notification inbox** (ADR-0041 point 6): the in-app channel's
  delivery *is* the `messaging_notifications` row (title, body, optional URL,
  topic, read state). The bell lives in the persistent layout and fetches its
  JSON feed once per browser page load — never on every request
  (lessons-from-lancore #5) — then stays current via `notification.received`
  broadcast on the recipient's private channel over Reverb (ADR-0025).
  Rendering-time filtering for inactive modules (D-BATCH-7) applies at read,
  not at send. The feed, the inbox page and the read endpoints serve one
  audience per host (`Inbox\InboxScope`): the current brand's
  participant-topic rows on a brand host; on the operator's admin host — where
  no brand resolves and `BrandScope` hardens to nothing (ADR-0029) — the
  operator-topic rows of the signed-in recipient across that operator's brands,
  read through `withoutBrandScope()` and never another operator's. A stored
  URL is always absolute, composed by the producer for the host it opens on.
  Delivery is idempotent on `message_id` (unique index, #308): the channel
  looks the row up by the envelope's `message_id` before writing one, so a
  retried envelope — the queue job retries three times on any exception —
  finds the row a previous attempt already wrote instead of duplicating it.
  The Reverb push is comfort, not the delivery: a failed broadcast is caught,
  reported and logged, and never fails the job. Rows have a third state,
  archived (`archived_at`, #315): archiving implies read, unarchiving stays
  read; the feed, the page and the unread count read `InboxScope::for()`
  (inbox only), the archive view `archivedFor()`, and the archive endpoints
  find their row through `including()` (the same host scope, archived or
  not). `ArchiveReadNotifications` archives what is already read; unread rows
  are never touched. Archived rows age out with the rest (retention
  unchanged). `inbox.changed` (ids only, none for the bulk archive, whose
  tabs refetch; on the recipient's private user channel, brand hosts only)
  keeps other tabs in step.
- **Delivery log**: attempts, provider message identifiers, deliveries, bounces
  and complaints, plus the suppression list built from hard bounces and spam
  complaints. Infrastructure, not a domain record — it exists so a support
  question about "did they get the mail" has an answer. The suppression list is
  per brand, not global, because ADR-0028 makes reputation per brand domain: a
  hard bounce on one brand's sending domain says nothing about deliverability on
  another's. `messaging_messages` carries two more columns for this:
  `attachments` (a list of `{disk, path, as, mime}`, what actually rode on the
  envelope — `SendMessage::log()` writes it from the request's attachment
  collection) and `resent_from_id`, set on a resend's fresh row to point back
  at the record an operator resent. Since #354 also `status_reason` — the
  refusal code of a refused row (`preferences`, `suppression_list`,
  `undeliverable_address`, the `reasonCode` `MessageSuppressed` carries),
  null for a row that was not refused — `correlation_key` (string 64, indexed
  with `recipient_id`), grouping the rows of one wave (`entry:<id>` for an
  announcement; null for a single send), and `bulk` (Mail quota above). A
  refusal for an address that can never receive mail (a reserved-TLD
  placeholder, #293) is logged `skipped`, not `suppressed`: it is neither a
  choice nor a list entry, and nothing about it changes by waiting; the other
  two refusals stay `suppressed`. Since #562 (ADR-0084) bounces are collected from a bounce mailbox (`messaging:collect-bounces`, `messaging:ingest-bounce`): each attributed bounce is a `messaging_mail_bounces` row (address, kind, status code, diagnostic, delivery id, linked suppression; 12-month retention with the log), a hard bounce or the third soft one within seven days suppresses the address (`hard_bounce`, `soft_bounce_repeated`), and the delivery row moves `sent` → `bounced` (still counted as sent; `status_reason` `hard_bounce`/`soft_bounce`). Every mail carries Konventix's own `Message-ID` and, with a bounce mailbox, a VERP envelope sender. The console's Sperrliste (`/admin/suppressions`, `ManageSuppressionList`) lists and lifts mail suppressions.
  The operator console (ADR-0048 decision 6, `/admin/messages`, gated
  `ViewMessageLog`) is the screen this exists for: an index filtered by
  brand/status/channel/template and searched by recipient email, and a detail
  page showing the meta, the payload, the rendered mail (sandboxed
  `<iframe srcdoc>`, redacted to `bodyRedacted: true` without
  `ViewMessageContent` regardless of whether the row stored a body) and the
  attachment names. `Actions\ResendMessage` (gated `ResendMessage`, its own
  capability — seeing the log does not imply sending again) rebuilds a
  `SendMessageRequest` from the stored row — payload wrapped in the new
  `Data\ArrayPayloadData` (the row kept only the rendered array, not the
  original module-owned Data class, and Messaging may not import a module's
  own payload type anyway), attachments re-checked against disk and dropped
  with a warning when gone — and hands it back to `SendMessage`, which logs a
  new row exactly like an original send (`MessageQueued` fires again); the new
  row's `resent_from_id` links it to the one it came from. `urgent: true` on a
  resend, so it bypasses digest/quiet-hours holds rather than joining an
  unrelated window. Refuses (`LogicException`, mapped to a redirect with
  errors) a record still `Queued`/`Held` — nothing to resend yet — and a
  `Skipped` one, whose address can never receive the resend either.
- **Two forms of attachment** (ADR-0061, narrowing the disk-only contract
  this module deliberately drew at Slice 2): `AttachmentData`'s constructor
  accepts either a disk and a path, or inline `content` capped at 64 KiB —
  exactly one of the two, enforced by the constructor, never both and never
  neither. `TemplatedMail::attachments()` builds `Attachment::fromData(...)`
  for the inline form and keeps `fromStorageDisk(...)` for the other.
  `Actions\ResendMessage::resolveAttachments()` only ever rebuilds the disk
  form — it matches on a stored `disk`/`path` pair and drops anything else,
  logged as if the file were missing from disk — so an inline attachment is
  silently dropped on resend today, even though its `content` did reach the
  log row (the row stores the whole `AttachmentData` shape it was handed;
  nothing strips inline bytes before writing it). Event's calendar file is
  the first inline consumer; Admission's ticket is deliberately never mailed
  at all, only downloaded, so the size ceiling has not yet had to say no to
  anything bigger. Two options of the inline form (F5c, Commerce's pickup QR):
  `contentId` (`name@host`) embeds the file in the HTML body as an inline part
  the body shows with `<img src="cid:{contentId}">` — an SVG attachment is not
  rendered by Gmail or Outlook, a CID PNG is — and `base64` says `content` is
  the base64 of the bytes, so a binary file survives the log row's JSON column
  (the 64 KiB ceiling counts the stored, encoded string). `TemplatedMail`
  adds the inline part to the Symfony message and leaves it out of
  `attachments()`. Console previews and the log's rendered body cannot
  resolve `cid:`, so a template guards its `<img>` on a payload flag.
- **The outbound pipeline**: its own queue name, retry and backoff policy, and
  the brand context carried into and restored inside the job (ADR-0010).
- **Notice types, chains and the on-call roster** (0.37.0, ADR-0095,
  D-NTF-01..13; see the section below): modules register notice types
  (`NoticeTypeRegistry`, like the `TopicRegistry`) and raise notices through
  `Notices\RaiseNotice`; Messaging owns the per-operator chains (stages, notice
  groups, targets, clock with night pause, stop on a reaction, once per stage,
  recipient guard, audit, history), the delivery modes, the 08:00 daily summary,
  acknowledging and the weekly on-call pattern with its exceptions. Payload and
  wording stay with the module that raises (ADR-0048 point 3); Messaging reads
  no foreign table (ADR-0004).
- **Rendering context**: the brand read model — name, canonical domain, sender
  identity, theme tokens for mail — and the recipient read model — display name
  and locale — both maintained from other modules' events.

## Does not own

| Nearby concept | Owned by |
|---|---|
| Whether a person wants a given notification | Messaging itself (ADR-0041 revised this line): preferences are rows per recipient/topic/channel stored here — Identity's settings navigation links to Messaging's preference page |
| Email address of record | Identity for accounts, Commerce for invoice recipients — Messaging resolves a recipient by ULID at send time |
| The business condition that triggers a message | the module owning the process — Messaging never watches for reasons to send, with one deliberate exception (ADR-0041 point 8): `AnnouncementPublished` and `DunningLevelRaised` *address* Messaging without naming a template ("Messaging alone decides what this means"), so for exactly those two the listener, topic and wording live here |
| Campaigns, subscriber lists, bulk marketing | Newsletter, behind a Listmonk client contract |
| Legal consent for marketing contact | Compliance holds the consent record; Messaging enforces deliverability from it |
| Chat, presence, direct messages between participants | Community |
| News articles and announcements | Content — Messaging may deliver a notification about one, the article stays there |
| Brand theme tokens and their contrast validation | Platform (ADR-0008) — Messaging consumes tokens for mail rendering |
| What a notice is about, who may see it, what a reaction is | the module that raises it, through the `NoticeSubject` contract (Support, Commerce) |
| Metric alerting (vmalert, Alertmanager) | the monitoring stack (D-NTF-12); chains page people about application notices only |
| Audit trail of who sent what | Compliance, from Messaging's contract events |
| Ticket and badge documents | Admission — Messaging attaches what it is handed |

The boundary that will be tested first: someone will want a listener in
Messaging on `OrderPaid` to send a receipt. That listener belongs in Commerce,
which then calls Messaging. Otherwise Messaging ends up knowing every module's
event catalogue, which is exactly the shape LanCore's god objects took. The
intent-event exception above is narrow on purpose: it applies only where the
emitting module's own contract declares that Messaging owns the
interpretation — `OrderPaid` declares no such thing.

## Public contract (events)

Events are the only way other modules may react to this one (ADR-0004).
Payloads carry ULIDs and scalars — never Eloquent models.

Most rows below are still a proposal and become binding when the event class
lands; `MessageQueued` has landed and its payload shape below is the binding
one.

| Event | Emitted when | Payload | Status |
|---|---|---|---|
| `MessageQueued` | A message is accepted for delivery | `message_id`, `brand_id`, `recipient_id`, `channel`, `template_key` | implemented |
| `MessageDelivered` | The transport accepts the message (provider callbacks may refine later) | `message_id`, `channel`, `provider_message_id`, `delivered_at` | implemented |
| `MessageFailed` | An attempt fails and will or will not be retried | `message_id`, `channel`, `failure_code`, `attempt`, `will_retry` | implemented |
| `MessageBounced` | A collected bounce was recorded for one of our deliveries (#562; after commit, once per bounce) | `message_id`, `brand_id`, `recipient_id`, `bounce_type` (`hard`/`soft`), `status_code`, `bounced_at` | implemented |
| `MessageSuppressed` | A channel's send is refused before dispatch (preferences or suppression list) | `message_id`, `brand_id`, `recipient_id`, `template_key`, `channel`, `reason_code` | implemented |
| `RecipientSuppressionAdded` | An address or recipient joins the brand's suppression list (consumed by Identity, #529: a `mail` entry with reason `hard_bounce` or `soft_bounce_repeated` on an active account's address marks the account undeliverable) | `suppression_id`, `brand_id`, `recipient_id`, `email`, `channel`, `reason_code`, `suppressed_at` | implemented |
| `RecipientSuppressionLifted` | A suppression is lifted (consumed by Identity, #529: clears a `hard_bounce` or `soft_bounce_repeated` mark) | `suppression_id`, `brand_id`, `recipient_id`, `email`, `channel`, `lifted_at` | implemented |
| `NotificationRead` | An in-app notification is marked read (first read only — re-reads emit nothing) | `notification_id`, `recipient_id`, `read_at` | implemented |
| `NotificationArchived` | An in-app notification is archived (first time only) | `notification_id`, `recipient_id`, `archived_at` | implemented |
| `NoticeStageReached` | A notice's chain stage fired, in the stage's transaction (auditable: `messaging.notice.stage-reached`; also feeds `support_escalations_total`) | `noticeId`, `noticeType`, `operatorId`, `brandId`, `subjectType`, `subjectId`, `stagePosition`, `notifiedUserIds`, `skippedUserIds`, `onCallGap` | implemented |
| `NoticeAcknowledged` | The first acknowledgement of a notice (auditable; by a person or through the signed mail link, `via`) | `noticeId`, `noticeType`, `brandId`, `subjectType`, `subjectId`, `userId`, `via` | implemented |

`MessageSuppressed` matters more than it looks: a module that believes it sent a
confirmation needs a way to learn that the platform declined to.

## Consumes

Events from other modules that this module listens to, and the read models it
maintains from them.

| Event | Owning module | Why |
|---|---|---|
| `UserRegistered` | Identity | Seed the recipient read model — ULID, display name, locale |
| `UserProfileUpdated` | Identity | Keep display name, locale and timezone current for rendering |
| `UserAnonymized` | Identity | Drop the recipient read model entry |
| `AnnouncementPublished` | Content | Intent event (ADR-0041 point 8, D-CNT-08): fan out to the announcement's notification audience — the brand's members (Identity's `Contracts\BrandAudience`), the event's confirmed registrants (Registration's `Contracts\RegisteredAudience`) or its assigned ticket holders (Admission's `Contracts\AdmittedAudience`), the last two narrowed to the brand's active members (`BrandAudience::activeMembersAmong()`); an empty event-based set logs a warning; no event (refused by the editor) → all members and a warning as a defensive net (#102) — once per entry, on the `content.announcements` topic; urgent bypasses digests and quiet hours, never the mail quota (`bulk`, #354) |
| `CommentPosted` / `CommentModerated` | Platform | Intent: tell the root comment's author about a visible reply on the `interactions.replies` topic (in-app default, mail opt-in), once per reply (`correlation_key = reply:<id>`); Platform's `ReplyNotices` decides who, Messaging only sends (#413) |
| `DunningLevelRaised` | Commerce | Intent event (ADR-0041 point 8): mail the billing contact a payment reminder on the non-suppressible `commerce.dunning` topic |
| `BrandCreated` | Platform | Seed the brand read model — name, canonical domain, sender identity |
| `BrandThemeUpdated` | Platform | Refresh the tokens used to render branded mail |
| `BrandArchived` | Platform | Stop delivery for an archived brand |
| `DataExportCompleted` | Compliance | Notify the subject that the archive is ready |
| `UserDeletionRequested` | Compliance | Purge inbox and log rows through Messaging's own `Gdpr/` handler |

All projections here must be idempotent and replayable: a read model rebuilt
from scratch has to produce the same rendering context (ADR-0004).

## Dashboard

`messaging.mails-sent` (community zone) shows mails sent per bucket. `messaging.mail-quota` (operator zone, operator users only; capability `messaging.manage-sender-identity` through `MailSettingsQuery`) shows the sending budgets of every brand in the console scope whatever brand is picked: one operator-wide figure, plus one dataset per brand that has its own mail transport (`MailQuota::scopeFor`).

## Capabilities

Declared in `src/Enums/Permission.php`. Roles that grant them are per-brand
data, not code (ADR-0013).

Proposed catalogue: `ViewMessageLog`, `ViewMessageContent`, `ResendMessage`,
`ManageMessageTemplates`, `ManageSenderIdentity`,
`ManageSuppressionList`. Seeing that a message was sent and reading its rendered
body are separate capabilities, since the body usually contains personal data.
`ManageSuppressionList` reads and lifts the Sperrliste and is granted to Operator Admin by migration (#562).

- **Token API and MCP tools, read only** (#665, ADR-0073, ADR-0096) under
  `/v1/brands/{brand}/…` (`routes/api/v1/messaging.php`): `GET messages` and
  `GET messages/{id}` (the delivery log as metadata), `GET suppressions`,
  `GET templates` (keys, locales, overridden yes/no) and `GET mail-quota`,
  over the console's own Queries (`view-message-log`,
  `manage-suppression-list`, `manage-message-templates`,
  `manage-sender-identity`), narrowed to the console scope and to the brand of
  the path. Operator decision 2026-11-05: an AI client sends and retries
  nothing, so there is no write endpoint (no resend, test mail, suppression
  change, template edit, chain or on-call) and nothing about SMTP/IMAP.
  No mail text either: no subject, body, payload, attachment names, provider
  id or bounce diagnostic, and no template source. A recipient is the address
  and person id as the console list shows them, unmasked, so the three tools
  that return them are `personalData` reads. Messaging is a kernel module, so
  no `ModuleGate` check applies. Lists are cursor-paged (the template
  catalogue, code, by key).

**Authorization is ADR-0015 (spec 2026-10-05 Part D).** Writes are authorizing Actions reached through `ActionDispatcher`; reads are `Query` classes under `Queries/`. The send API moved out of `Actions` into `Konventix\Messaging\Sending` in 0.27.0, because it is a service every module calls, not an operation for an actor. The held-mail sweep dispatches `FlushHeldMessages` as the system actor `messaging:flush-held`. The app-wide guard (`tests/Unit/ArchitectureTest.php`) walks every module, this one included; there is no module list.

## Mail

The four templates Messaging registers on its own behalf, distinct from the
per-module tables below (ADR-0048 point 3/4): two are the wording behind the
intent-event exception above (`messaging.announcement`, `messaging.dunning-
notice` — Content and Commerce declare only the event, Messaging owns the
template), one is the coalesced-hold carrier, and one is operator-only and
never reachable from a domain event.

`messaging.announcement` carries the title and the `/news/{slug}` link, and
— when the editor switched on "full text by mail" and the event brings a
`body` (#354) — the entry's plain text as `paragraphs` (paragraphs split on
blank lines, lines within them; `Announcements\AnnouncementPayloadFactory`,
shared with the test send). The template prints each line with `{{ }}`, so
Blade escapes it and the default stays guard-legal; the loop sits inside
`@isset ($paragraphs)` because a row held or resent from before the key
existed re-renders from its stored payload.

| Key | Trigger | Recipient | Topic |
|---|---|---|---|
| `messaging.announcement` | `Listeners\SendAnnouncementNotifications` on `AnnouncementPublished` (Content) | The announcement's notification audience (#102): every active member of the announcing brand (Identity's `BrandAudience`), the confirmed registrants of its event (`RegisteredAudience`) or the event's assigned ticket holders (`AdmittedAudience`), the last two narrowed to the brand's active members, an empty result logged; no event (refused by the editor) → all members and a warning as a defensive net. Once per entry (`correlation_key = entry:<id>`; a replayed event or unpublish → publish re-notifies nobody); a member missing from the recipient read model is skipped with a warning | `content.announcements` |
| `messaging.dunning-notice` | `Listeners\SendDunningNotice` on `DunningLevelRaised` (Commerce) | The invoice's billing contact, by address (no account required) | `commerce.dunning` |
| `messaging.comment-reply` | `Listeners\NotifyAuthorOfReply` on `CommentPosted` / `CommentModerated` (Platform) | The root comment's author (#413) | `interactions.replies` |
| `messaging.digest` | `Actions\FlushHeldMessages`, run by the `messaging:flush-held` sweep, coalescing a recipient/channel's due holds into one send | The recipient whose held sends coalesced | — (meta; carries the coalesced topics' own subjects and links, not one of its own) |
| `messaging.test-mail` | `Actions\SendTestMail`, the "Send test mail to me" button on the mail-settings edit page | The signed-in operator's own account email | — (never a domain event, gated `ManageSenderIdentity`) |

## Notification chains and on-call (0.37.0 — ADR-0095)

Design: issue #649 (D-NTF-01..13), ADR-0095. Operational notices that must not
be missed (a support report, a payment problem) run through a per-operator
chain instead of fanning out to every role holder. Support's escalation (#464,
D-ESC-01..12) moved here with unchanged behaviour; Commerce's ten operations
notices and `commerce.checkout-abandoned` use it. Metric alerting stays outside
(D-NTF-12). Admission's holder change and `messaging.dunning-notice` are not on
chains yet.

**Tables** (all additive, in Messaging's schema): `messaging_chain_stages`
(`operator_id`, `notice_type`, `position`, `delay_minutes`, `pause_at_night`,
`brand_ids`, on-call flag) with `messaging_chain_stage_members`, `_roles` and
`_groups`; `messaging_notice_groups` and `_members`; `messaging_notice_settings`
(per operator and type, the delivery mode); `messaging_notices` (one row per
case: type, operator, brand, subject, `dedupe_key` unique per type,
`stage_reached`, `next_stage_at`, `acknowledged_at`/`_by_user_id`, `payload`,
`summarised_at`); `messaging_notice_stage_runs` (the history: stage, who was
notified, who was skipped, when; unique per notice and stage);
`messaging_on_call_slots` and `messaging_on_call_overrides`.

**Contracts.**

| Contract | Direction | What |
|---|---|---|
| `Notices\NoticeType` + `NoticeTypeRegistry` | module -> Messaging | A module registers a type at boot, like a topic: key `<module>.<kind>`, label, `topicKey`, `templateKey`, `subjectType`, `defaultDelivery`, `defaultChain` (`DefaultNoticeStage` list, at most ten), optional `summary` class and `acknowledgeable` (false when the subject has reactions of its own). Support registers `support.request-opened`; Commerce `commerce.<kind>` for each `OperationsNoticeKind`, including `commerce.checkout-abandoned` |
| `Contracts\NoticeSubject` | module implements, Messaging asks | `viewers(operatorId, brandId)` (who may see the subject: the recipient guard of D-ESC-09 and the rule for acknowledging), `hasReaction(subject)` (the module's own reaction that stops the chain), `payload(subject)` (built when a stage fires; null sends the payload the notice was raised with). Registered with `registerSubject()`. Called inside the stage transaction: reads only |
| `Contracts\NoticeSummary` | module implements | Builds the daily summary payload from `NoticeSummaryInput` (the collected entries); `templateKey()` names the mail; null means nothing to report. A type without one gets `GenericNoticeSummary` |
| `Contracts\OnCallRoster` | seam Messaging binds itself | `usersOnCall(operatorId, at)` returns the account ids on call at an instant; empty is a gap. Bound to `Notices\StoredOnCallRoster` (the weekly pattern plus overrides, override first) |
| `Notices\RaiseNotice` | module -> Messaging (system-only Action: a module's listener dispatches it as `Actor::system('<module>:<what>')`, a module Action composes it with `->handle()`) | Takes a `NoticeRequest` (type, brand, subject type and id, dedupe key, typed payload, optional operator and `occurredAt`). Returns a `RaisedNotice`. Idempotent per `(type, dedupe_key)`; delivery `Off` records nothing, `DailySummary` records the entry without stages, `InAppOnly` notifies stage 1 at once, `Chain` arms the clock |
| `Actions\AcknowledgeNotice` | person or signed link | The first acknowledgement stamps `acknowledged_at`, stops the clock and emits `NoticeAcknowledged`; a second changes nothing. Allowed for whoever the type's `NoticeSubject::viewers()` lists; refused for a type that is not `acknowledgeable` |

**Delivery modes** (`Notices\NoticeDelivery`): `chain`, `daily_summary`,
`in_app_only`, `off`; the default comes from the type, the operator's choice is
a `messaging_notice_settings` row.

**Clock.** `Notices\NoticeClock::dueAt()` counts a stage's delay from the
notice (stage 1) or from the previous stage and skips the night (22:00 to 08:00
in the brand's zone, `NoticeTimezone`; the application zone for a notice
without a brand) for a stage with the pause on. Limits in `ChainLimits`: stage 1
from 0, later stages 5 to 10 080 minutes, at most ten stages. A configured chain
replaces the type's default as a whole; with none saved, `DefaultNoticeStage`
applies (D-ESC-08 for Support, D-NTF-06 for Commerce).

**Commands and schedule** (`MessagingServiceProvider::registerSchedule()`):
`messaging:advance-notices` every minute, `withoutOverlapping(10)`, fires due
stages through `Actions\AdvanceNotice` (lock, re-read, idempotent per
notice and stage, recipient guard, `NoticeStageReached`);
`messaging:send-notice-summaries` hourly, `withoutOverlapping(30)`, sends per
brand and type once the brand's clock has passed 08:00 to the people of stage 1
(`Actions\SendNoticeSummaries`); nothing recorded, nothing sent. Both dispatch
as system actors.

**On-call** (D-NTF-10, D-NTF-11). One roster per operator, no areas: weekly
slots (weekday, start, end, people, across midnight allowed) and overrides
(start, end, people, none = an explicit gap, at most 366 days). The zone is
`Notices\OnCallZone`: the one most of the operator's brands share. A stage with
the on-call target resolves the roster when it fires; when nobody is on call
the stage counts as reached with nobody notified, the stage run records it
(`onCallGap` on the event) and the next stage is due at once.

**Console.** `/admin/notifications/chains` (chains, groups, the delivery mode
per type; `admin.notifications.chains.*`, `admin.notifications.groups.*`) and
`/admin/notifications/on-call` (the pattern, exceptions, "on call now", gaps in
the next seven days; `admin.notifications.on-call.*`). Gate
`messaging.manage-notice-chains`, operator-only (`Permission::operatorOnly()`),
granted by migration to every role holding `support.manage-escalation`. The
inbox acknowledges through `notifications.acknowledge`, the case page through
`messaging.notices.acknowledge`, the mail link is a signed route
(`messaging.notices.acknowledge.show`/`.store`) valid seven days (`NoticeLinks::ACKNOWLEDGE_LINK_DAYS`).

**Retention.** `ForgetNotices` removes a subject's notices when the module
purges the subject (Support's retention purge).

## Activation

Kernel module. Always active for every brand and not gateable: its provider sets
`$gateable = false` and its routes carry no `ensure-module` middleware. A brand
cannot switch off transactional messaging without breaking password resets,
confirmations and legal notices. Two adjacent things *are* configurable as data
and should not be confused with activation: which channels a brand has
configured, and whether an individual template key is enabled for it.

## Open questions

- ~~Does each brand get its own mail transport and credentials, with SPF and
  DKIM on its own domain, or does one shared transport send on behalf of all
  brands?~~ Settled by ADR-0028: each brand carries its own transport
  configuration (or falls back to the application's default mailer when
  unconfigured), resolved from BrandContext at send time. Consequence beyond
  the transport itself: the suppression list (Backlog, see "Owns" above) is
  per brand, not global — a bounce on one brand's domain says nothing about
  another's.
- ~~Does web push ship at release, or are mail plus in-app enough for the
  Phase 2 definition of done?~~ **Decision log Round 6 (D-MSG-02, user
  override):** ships at release — a push `MessageChannel` driver joins mail
  and in-app.
- ~~Digests, batching and quiet hours: a shift plan changing five times in an
  hour should not produce five mails. Is that a Messaging concern or the
  emitting module's?~~ **Decision log Round 6 (D-MSG-03, user override):**
  Messaging's concern — it owns digest windows and quiet hours as
  infrastructure. Modules keep sending per-change; Messaging coalesces.
- ~~How template payloads are versioned when the emitting module changes
  shape — a queued message may render after a deploy that changed its payload
  type.~~ **Decision log Round 7 (D-BATCH-7):** template payload Data classes
  change additively only; a breaking shape change requires a new template
  key, protecting queued messages across deploys.
- ~~How long the delivery log is kept, and whether that retention is
  Messaging's own decision or a rule published by Compliance. **Still open**
  after the Round 6 gate review — pairs with Compliance's own open
  audit-retention question, since both are "how long do we keep an
  infrastructure record" questions that likely want the same answer.~~
  **Decision log Round 7 (D-CPL-01):** retention is a Compliance-published
  rule — delivery log 12 months, audit trail 36 months.
- ~~Whether an in-app notification for a module that is inactive for a brand
  is suppressed at send time or filtered at render time.~~ **Decision log
  Round 7 (D-BATCH-7):** filtered at render time, not suppressed at send.
