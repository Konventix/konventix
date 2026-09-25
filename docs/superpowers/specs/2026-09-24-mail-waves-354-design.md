# Mail waves to all accounts of a brand (#354)

Date: 2026-09-24. Status: approved design (operator decisions 2026-09-24), refined against the code in §3.
Release: 0.10.5. Issue: #354 ("Rundmail an alle Konten einer Brand in Wellen"), prerequisite of #158 (C18, the post-cutover welcome mail — "zuerst an die interne Allowlist, dann an alle", provider rate limit respected).
Touches: Content, Messaging, Identity. Decisions this rests on: ADR-0004 (events and contracts are the only coupling), ADR-0041 (topics, delivery log, suppression, digests; point 8 — `AnnouncementPublished` is an intent event whose listener lives in Messaging), ADR-0003 (registration ≠ activation; Content, Messaging and Identity are all non-gateable, so no listener gate is owed), ADR-0009 (typed Data), ADR-0010 (brand ownership), ADR-0013 (capabilities), ADR-0014 (ULIDs), ADR-0068 (locales), D-CNT-07/D-CNT-08 (audience and urgency are intent only).

## 1. Goal

An operator or brand admin writes one announcement, sends it to a short allowlist of addresses to see exactly what people will get, publishes it, and every account that belongs to the brand receives it once — full text, in the recipient's own language — in waves the mail provider accepts. The console shows how far the wave has got and roughly when it will be done. Placeholder addresses from the Steam import (#293) never see a mail attempt and are visible in the log as skipped.

First user: the welcome mail after the cutover (#158) — 253 imported accounts over the shared default transport (100/h, 500/d), about three hours. Later: notices before an event.

## 2. Context and existing mechanism

Verified 2026-09-24 on `develop` (the "Was es schon gibt" section of #354 is binding and holds):

- **Publishing.** `Content\Actions\PublishEntry::handle()` → `announce()` emits `ContentEntryPublished` and, for `ContentType::Announcement`, `AnnouncementPublished(entryId, brandId, eventId, slug, title, urgency, audience, publishedAt)`. `PublishScheduledEntries` calls the same `announce()` when a scheduled entry goes live. Republishing a live entry is a no-op, but unpublish → publish announces again. `announce()` calls `event()` inside `PublishEntry`'s `DB::transaction()`.
- **The entry body is plain text.** `ContentEntry.body` is a free textarea; `/news/{slug}` (`content/Show.vue`) prints it as text with `whitespace-pre-line`, deliberately not `v-html` — there is no HTML renderer or sanitiser in Content.
- **Fan-out.** `Messaging\Listeners\SendAnnouncementNotifications` (queued, queue `messaging`) iterates `Recipient::query()->cursor()` — the operator-global recipient read model — and sends `messaging.announcement` (`AnnouncementData(title, ?url)`) on topic `content.announcements` (channels in-app, push, mail; suppressible; digestable), `urgent` when the entry's urgency is `urgent`. The SPEC's Mail table already says "per-brand narrowing waits on an Identity signal". **Defect:** an announcement of brand A reaches every account of every brand.
- **Waves already exist.** `Mail\MailQuota` holds a non-urgent mail over the budget as `held` / `hold_reason = mail_quota` until the next free window; `messaging:flush-held` (every minute) releases it and re-checks the quota. **But `urgent` bypasses the quota** (`SendMessage`, the `$channel === Channel::Mail && ! $request->urgent` guard): an urgent announcement to 253 accounts would burst straight into the provider's wall.
- **Digest.** A normal announcement is held 30 minutes per (recipient, channel) and pushed out of quiet hours (22:00–08:00); several held items for one recipient coalesce into `messaging.digest`, which lists subjects and links only.
- **Placeholders are already refused on the mail channel.** `SendMessage::refusalFor()` returns `undeliverable_address` for any `.invalid` address (`Channels\UndeliverableAddress`, the whole RFC 2606 TLD — Identity's `Profile\PlaceholderEmail::DOMAIN` is `pending.invalid`, and its docblock says Messaging refuses the TLD "without knowing this class exists"). The row is written `suppressed`; the reason travels only on `MessageSuppressed`, never on the row. In-app and push still reach the account.
- **Delivery log.** `messaging_messages` (`MessageRecord`) has no correlation column and no reason column. Console: `MessageLogAdminController` (`/admin/messages`, `ViewMessageLog`), filters brand/status/channel/template, pages `admin/messages/{Index,Show}.vue`, `columns.ts`.
- **Test mail precedent.** `Actions\SendTestMail::handle(Brand, string $toEmail)` sends `messaging.test-mail` address-only.
- **Template guard.** `TemplateRegistryTest` ("keeps every registered template's subjects and bodies guard-legal") runs every shipped default through `TemplateOverrideGuard`, which refuses `{!! !!}` outright; "a template that needs an exception here needs a payload field instead". `@foreach ($a as $b)` and `{{ $field }}` are allowed.
- **Cross-module surface.** `tests/Unit/ArchitectureTest.php` lets other modules import Messaging's `Actions`, `Data`, `Templates`, `Topics`, `Enums` — not `Contracts`, not `Models`. Identity already imports Messaging's registration surface. Contract precedents: `Platform\Locales\UserLocaleLookup` and `Compliance\Gdpr\SubjectResolver`, both bound by Identity.
- **Accounts.** `Identity\Models\BrandMembership` (`user_id`, `brand_id`, unique pair, `BelongsToBrand`); `User.state` is `AccountState` (`active`, `locked`, `anonymized`, `merged`).
- **Capabilities.** `content.manage-entries` (authoring), `content.publish-entries` (lifecycle), `messaging.view-message-log`.

## 3. Design decisions

1. **Full text is a per-entry switch.** `content_entries.mail_full_text` (boolean, not null, default false); `ContentEntryData::$mailFullText` (default false) and the entry editor's switch "Send the full text by mail", shown for announcements only; `CreateEntry`/`UpdateEntry` store it only for announcements, the way they already drop `urgency` on other types.

2. **The event carries the plain-text body, Messaging escapes it.** `AnnouncementPublished` gains a trailing `?string $body = null`, set by `announce()` only when the switch is on and the body is not blank. *Refinement of the approved "rendered, sanitised HTML + `{!! $bodyHtml !!}`":* Content has no HTML renderer to reuse — `/news/{slug}` prints plain text — and `{!! !!}` in a shipped default fails `TemplateRegistryTest` by design. So the body travels as the plain text the reader sees on `/news/{slug}`, and Messaging turns it into escaped paragraphs: `AnnouncementData` gains `array $paragraphs` (`list<list<string>>` — paragraphs split on blank lines, lines within a paragraph), and `messaging.announcement` prints them with two nested `@foreach` loops and `{{ $line }}<br>`. Sanitisation is Blade's own escaping in Messaging's template — the only place the text meets HTML — and the template stays guard-legal, so an operator can still round-trip it through the template editor. The link stays.

3. **Recipients are the brand's active members.** A consumer-owned contract `Messaging\Contracts\BrandAudience::memberIdsOf(string $brandId): iterable<string>`, bound by Identity (`Identity\Audience\MembershipBrandAudience`): the `user_id` of every `brand_memberships` row of the brand whose account is `active` (locked, anonymized and merged accounts are left out), each once. `ArchitectureTest` gains `Contracts` in Messaging's importable segments. *Refinements:* (a) no `$audience` parameter — `everyone` and `logged-in` both mean "all members" for mail today (Messaging can only reach accounts; the difference is a visibility rule of the public site, D-CNT-07), and a future narrowing to "registered for the event" / "admitted" would come from Registration or Admission, not from Identity; (b) placeholder accounts stay **in** the audience. Messaging already refuses their mail channel with its own predicate, and keeping them in means they still get the in-app notice (useful: it is how a Steam-only account learns anything). What changes is how the refusal is logged — decision 4.

4. **Skipped is a status, and every refusal keeps its reason.** `MessageStatus::Skipped` (`skipped`) — "never attempted because it can never arrive" — and a new `messaging_messages.status_reason` (string 32, nullable). `SendMessage` writes an `undeliverable_address` refusal as `skipped` with `status_reason = undeliverable_address`; `preferences` and `suppression_list` stay `suppressed` and now also store their reason. `MessageSuppressed` still fires for all three with the same `reasonCode` — the contract event is unchanged. `ResendMessage` refuses a skipped row (it would only be skipped again). Accounts missing from the recipient read model are not sendable at all (`SendMessage` throws); the listener skips them with one `Log::warning` naming the count and ids instead of aborting the wave, and the runbook checks for them before publishing (`identity:replay-profiles` fills the gap).

5. **A fan-out never bypasses the mail quota.** `SendMessageRequest` gains `bool $bulk = false`; `SendMessage` applies the quota hold to a mail envelope when `! $urgent || $bulk`. The announcement listener sends `bulk: true`. An urgent announcement therefore still skips the digest window and quiet hours, but its mail waves like any other. A console resend and the test send stay non-bulk (bypass, still counted). *Added to the approved design:* without it the acceptance criterion "über dem Budget gehalten" fails for any urgent announcement, and the welcome mail is exactly where an operator reaches for "urgent".

6. **One wave per entry, ever.** `messaging_messages.correlation_key` (string 64, nullable, index `(correlation_key, recipient_id)`), set through `SendMessageRequest::$correlationKey` to `entry:<entryId>` by the listener. Before sending to a chunk of members the listener reads which of them already have a row under that key and skips them — so a retried queued listener, a replayed event, or unpublish → publish never mails anyone twice. Consequence, stated in the SPEC: re-publishing an announcement no longer re-notifies.

7. **Test send.** Console action "Send test" on an announcement's edit page, gated `content.manage-entries`: `POST /admin/content/{entry}/test-mail` with `addresses` (1–10 distinct valid emails, prefilled with the operator's own address), throttled. Content calls a Messaging Action `SendAnnouncementTestMail::handle(brandId, entryId, slug, title, ?body, addresses)` — the same payload factory the listener uses, so the mail is the later mail: `recipientId: null`, the address, the brand's locale (what a member who follows the brand gets), `topicKey: 'content.announcements'` (so the layout's footer carries the same preferences link — *refinement of "topic null"*; with no recipient id the topic resolves to mail only and no preference gate), `urgent: true` (no digest wait, no quota wait, still counted), `correlationKey: entry:<id>:test`. It uses the **saved** entry (title, body, switch); the button is disabled while the form has unsaved changes. It never publishes and never emits `AnnouncementPublished`.

8. **Progress.** A Messaging read Action `SummariseMailWave::handle(string $brandId, string $correlationKey, ?CarbonInterface $now = null): MailWaveSummaryData` — counts of the wave's **mail-channel** rows by status (`sent`, `queued`, `held`, `failed`, `suppressed`, `skipped`, `total`) and `expectedDoneAt` (ISO or null). *Refinement of "through a contract":* Messaging's `Actions`/`Data` are already the allow-listed cross-module surface, so Content calls the Action and reads a Data object; it never touches a Messaging model. The estimate is `MailQuota::estimateDrain(MailQuotaScope, int $pending, ?CarbonImmutable $now)`: walk forward hour by hour from the scope's current usage, spending the hourly remainder and the daily remainder (reset at the budget's midnight), until `held + queued` is spent; the answer is the start of the window the last mail leaves in (now, if it fits in the current one), and never earlier than the latest digest `hold_until` still pending. It ignores other mail sharing the budget, so the page says "about". The message log gets a `correlation` query filter (free value, like `template`), a visible "Showing one wave: <key> · Clear" line, and `statusReason` / `correlationKey` on the detail page. The entry's edit page shows a "Mail" card: tiles, the estimate, a link to the filtered log (only for a viewer holding `messaging.view-message-log`), and the test-send form.

9. **Runbook.** `docs/runbook-eventula-migration.md` gains "Schritt 4 — Willkommens-Mail (#158)": recipient read-model check → template-override check → write the announcement (switch on) → save → test send to the allowlist → read it → publish → watch the card and the log → bounces to the suppression list. `docs/operations.md` "Mail quota" corrects "an urgent announcement is never held" and describes a wave.

## 4. Data flow

```
console Edit.vue ──PUT──▶ UpdateEntry  (mail_full_text saved)
        │
        ├──POST test-mail──▶ AnnouncementMailController::test
        │                     └─▶ Messaging\Actions\SendAnnouncementTestMail
        │                           └─▶ AnnouncementPayloadFactory ─▶ SendMessage × addresses
        │                                 (address-only, brand locale, urgent, entry:<id>:test)
        │
        └──POST publish──▶ PublishEntry::announce()
                             └─ DB::afterCommit ─▶ AnnouncementPublished(…, body)
                                                    │ queued, queue `messaging`
                                                    ▼
                             SendAnnouncementNotifications
                               BrandAudience::memberIdsOf(brandId)   ◀── Identity binds
                               chunk 500: Recipient rows + already-sent ids (entry:<id>)
                               SendMessage(recipientId, bulk, correlationKey entry:<id>)
                                 ├─ in-app / push (digest unless urgent)
                                 └─ mail: skipped (.invalid) | suppressed | held (digest / mail_quota) | queued
                                                    │
                                    messaging:flush-held releases per window
                                                    ▼
Edit.vue "Mail" card ◀── SummariseMailWave(brandId, entry:<id>) ◀── ContentAdminController::edit
```

## 5. Error handling

- **Missing recipient projection.** Skipped with one `Log::warning` per chunk (count and user ids), wave continues; runbook pre-check catches it before publishing.
- **Listener retry / replay / re-publish.** Idempotent on `(correlation_key, recipient_id)`; a member already holding any row under the key is skipped.
- **Brand template override.** An override of `messaging.announcement` written before 0.10.5 has no paragraph loop and silently drops the full text. Not blocked in code (overrides are the brand's choice); the runbook checks the Message templates page for an override badge, and the template editor's preview shows the sample paragraphs.
- **Digest coalescing.** A normal-urgency full-text mail that lands in the same 30-minute window as another announcement for the same recipient arrives as a digest line (subject + link, no body). Documented in the runbook ("no second announcement within 30 minutes of the wave"); not changed.
- **Long body on push.** `PushChannel` limits the push body to 240 characters (web push payloads cap at about 4 KB); the full text stays in mail and the in-app inbox (the bell already truncates).
- **Test send validation.** Non-announcement → 422 on `addresses`; more than 10, duplicates or invalid addresses → 422; a suppressed test address produces a `suppressed` row like any send.
- **Admin host.** Every Messaging read in the summary and the log filter uses `withoutBrandScope()` with an explicit `brand_id` (`.ai/rules/app-modules-src.md`); Identity's audience query escapes `BrandScope` because it runs on the queue and may run on the admin host.

## 6. Testing

- **Wave, end to end** (Messaging): two brands; brand A members with locales `de` and `en`, one account member of both brands, one placeholder `steam-…@pending.invalid`, one locked account; brand B one member. Publishing a full-text urgent announcement of brand A mails exactly the three reachable A accounts, once each, with the paragraphs in the body and the subject/body in each recipient's language; the placeholder has a `skipped`/`undeliverable_address` mail row and an in-app notification; brand B's member and the locked account have no rows; replaying the event and unpublish → publish add no rows.
- **Quota** (extends `MailQuotaTest`): per-hour budget 2, three members, a normal full-text announcement: after the digest window the sweep releases two and re-holds the third for `mail_quota`; the next hour's sweep sends it. The same with `urgency: urgent` holds the third at accept time (the `bulk` rule).
- **Skipped / reasons** (`UndeliverableAddressTest` updated, `SendMessageActionTest`): `.invalid` → `skipped` + reason, `MessageSuppressed` still dispatched; preference refusal → `suppressed` + `preferences`; resend of a skipped row refused.
- **Audience** (Identity): members of the brand only, each once, placeholder included, locked/anonymized/merged excluded, other brand excluded.
- **Template**: renders escaped paragraphs (`<script>` in the body arrives as text); still guard-legal (existing `TemplateRegistryTest` loop); sample renders.
- **Test send** (Content console): addresses validated and capped, mail sent to each address with the full text, entry still draft, `AnnouncementPublished` not dispatched, rows under `entry:<id>:test`; 403 without `content.manage-entries`.
- **Summary and log** (Messaging): counts per status on the mail channel only; `estimateDrain` hand-derived for 253 pending at 100/h (19:10 UTC → 21:00 UTC) and for a daily cap crossing midnight; the log filters by `correlation`; the edit page carries `mailWave` and `mailLogUrl`.

## 7. Out of scope

- Newsletter / marketing campaigns, segments, tracking, unsubscribe-from-campaign (SPEC Messaging "Does not own" → Listmonk).
- Manual control of waves (pause, resume, per-wave size): the provider budget drives the waves; to go faster an operator raises the brand's budget on the mail-settings page.
- Audience narrowing to "registered for the event" / "admitted" (a later contract from Registration/Admission).
- Rich text / HTML bodies for entries; push and in-app changes beyond the push body limit.
- A resend of a whole wave; `ResendMessage` does not copy `correlation_key`.


### 3.5a Bulk share — the wave never takes the whole quota (operator decision 2026-09-24)

A bulk send may use only `messaging.mail_quota.bulk_share` (default 0.7, `MAIL_QUOTA_BULK_SHARE`) of each hourly and daily window; the remainder stays for transactional mail (order confirmations, password resets, dunning). `MailQuota::holdFor(..., bulk: true)` applies the reduced limits; non-bulk mail keeps the full limit. The drain estimate counts with the share. For a send that must go faster than the shared netcup budget allows, the brand gets its own transport at a volume provider (ADR-0028) with a matching quota override — configuration, not code.
