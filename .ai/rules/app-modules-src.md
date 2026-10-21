---
paths:
  - 'app-modules/*/src/**'
---

# App Modules Src

## BrandScope hardens to zero rows on the admin host — escape it in relation counts too
On the operator admin host BrandScope adds WHERE 1=0 (ADR-0029 hardening). withoutBrandScope() on the parent query is NOT enough: relation queries, withCount() subqueries and $model->relation()->count() re-apply the scope on the related model and silently read 0/empty. Any admin-host code touching brand-owned relations must escape per relation: withCount(['x' => fn ($q) => $q->withoutGlobalScope(BrandScope::class)]) or RelatedModel::withoutBrandScope()->where(...). This deleted referenced media files in dev before a test caught it.

The escape is owed on **listener paths too**, not only in controllers. A Commerce event consumed synchronously inside a console request runs on the admin host, so `Registration::withoutBrandScope()` followed by `loadMissing('registrationType')` still reads null — and escaping the parent relation alone is not enough either: `$type->quotas()` re-applies the scope on the *related* model, so the read comes back empty and a capacity check passes vacuously. Escape on every level, including inside a nested `whereHas('a.b', ...)`. See `Konventix\Registration\Actions\Concerns\LoadsRegistrationType` and `PromoteFromWaitlist`. This ate an 11.90 EUR Stripe refund on dev and then swallowed the seat it freed (#236).

## A Blade directive glued to a preceding/following word is left as literal text — MessageTemplate subjects and bodies both go through Blade::render()
Messaging's `TemplateRenderer` runs both the subject and the body through `Blade::render()` on a raw string. Blade's directive regex only recognises `@word` when it has a non-word boundary on both sides: `bezahlt@else` and `AAA@endif` (no space/newline before `@else`/`@endif`) do not match, so the directive is left as literal `@else`/`@endif` text and everything from the previous directive onward silently fails to compile as intended — `@if($p)\nA\n@else\nB\n@endif`, or the same with spaces around each directive, compiles correctly. This is core Blade behaviour, not a package interaction — always put whitespace or a newline around every directive in a template string. Prefer two template keys over one template branching on `@if($paid)…@else…@endif` anyway (see `commerce.invoice-issued` vs `commerce.invoice-paid`, `CommerceServiceProvider::registerMessageTemplates()`) — the caller (e.g. `SendInvoiceMail`) picks the key, and per-brand template overrides (`TemplateOverride`) stay branch-free.

## A sweep asks the provider outside the row lock, and "I could not ask" never cancels
`ExpireCarts` and `ExpireRegistrationOrders` ask the PSP whether an order's open
hosted session was paid before they cancel it (#231,
`Actions\Concerns\AsksThePspBeforeCancelling`, `Settlement\HostedPaymentProbe`).
Two rules that cost real money on dev: the question happens **before** the
transaction, never while holding a row lock — a provider's latency would
otherwise block everything else that touches the order — and the answers are not
interchangeable. "Not asked" (the run's probe budget ran out), "could not be
reached", "the provider says the money is still travelling" and "nothing was
paid" are four different states, and only the last cancels immediately. A sweep
that cancels on "I do not know" releases the seat of an order somebody has paid
for, which is the failure the question was added to prevent. Every clock that
does eventually release such an order starts at the end of the *payment window*
(`Settlement\PaymentWindow::endsFor()`), not at `orders.created_at`: a checkout
hold is renewed on every new attempt, so the order's age is not the attempt's.

## What `BrandCache` holds is invalidated by model events — a query-builder write must bump by hand
Platform's `Caching\BrandCache` (0.24.0) caches per brand what every request reads: host → ids, identity, menu, footer, theme options, navigation flags, storage URLs. `Caching\InvalidateBrandCache` observes each source model and Pennant's events and bumps the brand's version after commit. A query-builder `update()`/`delete()`/`insert()` fires no model event, so a write path that replaces rows wholesale (`UpdateBrandMenu`, `UpdateFooterLinks`, `UpdateFooterColumns`) calls `InvalidateBrandCache` itself — an emptied list otherwise stays cached for the TTL. Adding a reader to `BrandCache` means adding its source model to `registerBrandCacheInvalidation()` too — or, for a reader outside Platform (Commerce's `BrandShopCatalogue`), an observer in the owning module that calls `InvalidateBrandCache::brandChanged()` (after commit) only when what the reader reads changes, since every bump also drops the brand's menu, footer and guest pages. Cached values are plain arrays, never models or Data objects (config.md, the unserialize allowlist), and anything per viewer (PageAccess, capabilities) is filtered after the cache, never inside it.

## A holder change asks the ticket locks under the row lock; a ticket that ends emits `AdmissionRevoked`
Since 0.34.0 (ADR-0085) another module can lock an admission against holder changes (`admission_locks`, a competition entry or a pickup order resting on the ticket). Every Admission path that changes `holder_user_id` for a person — today `AssignHolder`, `UnassignHolder`, `ClaimAdmission`, `IssueAdmissionClaimLink` — calls `Support\AdmissionLocks::refuseHolderChange()` inside its transaction **after** `lockForUpdate()` on the admission row, the same row lock `LockAdmission` takes; asked before the lock, a lock request in the same instant slips past it (`IssueAdmissionClaimLink` alone asks without the row lock: it offers only holder-less tickets, which no request locks, and locking the admission before the link would deadlock against `ClaimAdmission`). The opposite direction is never refused: whatever ends an admission (cancellation, reduction, refund, crew release, a future `Expired` producer) must emit `AdmissionRevoked`, because `ReleaseLocksOnAdmissionRevoked` is the only thing that removes the locks and tells the origin module (`AdmissionUnlocked`, `revoked`). A revocation that skips the event leaves a lock on a dead ticket and the competition entry it backs standing. Outside Admission, ask "holds a valid ticket?" through `Platform\Audience\TicketHolding`, never `EventAudience`, which also counts registrations and shifts.
