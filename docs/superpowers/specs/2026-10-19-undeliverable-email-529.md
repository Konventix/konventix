# Undeliverable e-mail addresses (#529) — rulings for 0.29.1

Date: 2026-10-19. The issue #529 is the specification; this note settles what it leaves open or what the code contradicts (inventory of develop 1729fc0f). Released as patch 0.29.1 on top of 0.29.0, milestone 0.29.1.

## Rulings

**U1 — Style.** Identity is not yet converted to ADR-0015 (step 5, 0.31.0). The two new Actions `MarkEmailUndeliverable` and `ClearEmailUndeliverable` are written in the standard already (`AuthorizingAction` + `AuthorizesRows`, capability `identity.manage-users`, system actors pass) because the listener dispatches them as a system actor and 0.31.0 would otherwise rewrite them. The existing Identity Actions (`UpdateUserAccount`, `SetAccountEmail`, …) and the console controller keep their current style (`Gate::authorize` in the controller); they convert in 0.31.0.

**U2 — "Unverified" while undeliverable.** `User::hasVerifiedEmail()` answers false while `email_undeliverable_at` is set, even if `email_verified_at` is set. Fortify's notice then never bounces a marked account away, the shared prop and the `verified` gates agree, and verifying the dead address again (an old link) cannot end the state — only a new address (or the console) does. Marking still clears `email_verified_at` as the issue says.

**U3 — No mail to a marked address.** `User::sendEmailVerificationNotification()` does nothing while the account is marked; `POST /email/verification-notification` for a marked account redirects to `verification.notice` without sending. The banner shows no "Resend" for marked accounts (issue).

**U4 — One place clears the mark.** A `saving` hook on `User` clears both columns whenever `email` changes on an existing row and the same save does not set `email_undeliverable_at` itself. It covers the profile form, `SetAccountEmail`, the console and any future writer. `saveQuietly()` and mass updates bypass it; no writer of `email` uses them.

**U5 — Merge.** `MergeUserAccounts` never changes the surviving account's address (the closed account keeps its own and becomes `Merged`), so there is nothing to clear on merge; the listener ignores accounts that are not `Active`. The acceptance criterion "Merge" is met by the hook (U4) for any future merge that moves an address and by a test that a merged account is never marked.

**U6 — Matching.** The listener reacts to `RecipientSuppressionAdded` with channel `mail`, reason `hard_bounce` and an address that equals the account's current address case-insensitively (`lower(email) = lower(?)`); recipient-bound suppressions without an address are ignored (issue: address). `RecipientSuppressionLifted` carries no reason: the listener clears only marks whose stored reason is `hard_bounce`. Both run as `Actor::system('identity:mail-bounce')`. A bounce recorded for one brand marks the account everywhere (accounts are operator-wide).

> **Amended 2026-10-20 (#562, D7 of `2026-10-20-mail-bounce-collection-design.md`):** both listeners use one allowlist, `UndeliverableReason::bounceReasons()` = `hard_bounce`, `soft_bounce_repeated`. A suppression with either reason marks the account with that reason; a lift clears a mark whose stored reason is in the list. `operator` and every other code are ignored as before.

**U7 — Exactly one notice.** The in-app notice `identity.email-undeliverable` is sent by `MarkEmailUndeliverable` on the transition unmarked → marked only (any source: bounce or console). A second suppression event, or marking an already marked account, sends nothing. Mark → lift → mark again is a fresh transition and sends again.

**U8 — The form.** `auth/SetEmail` gets a variant `undeliverable` (masked current address, "kommt nicht mehr an", and for accounts with a password "Du meldest dich danach mit der neuen Adresse an."). An account that has both a placeholder and a mark gets the placeholder variant. The marked address is refused case-insensitively with a validation error.

**U9 — Redirects.** After a successful login (password, two-factor, passkey, Steam) the consent redirect (#205) wins if outstanding; otherwise a `mustChangeEmail()` account goes to `verification.notice`, keeping `url.intended`. A web-group middleware redirects a marked or placeholder account once per session on a plain GET page request; it skips JSON, Inertia partial reloads, non-GET, the notice and verification routes, `account-email.store`, logout, the legal texts and consent routes, and the operator console host (staff use the console; the form lives on the brand host).

**U10 — Console.** Edit page: badge "E-Mail unzustellbar seit <Datum> (<Grund>)", "Als unzustellbar markieren" (reason required) and "Markierung aufheben" (`identity.manage-users`). An admin address change sends the verification link to the new address — built on the brand host the account belongs to (`AuthMailer::resolveBrandId`), never on the admin host — unless "Adresse als bestätigt markieren" is ticked, which sets `email_verified_at = now()` and sends nothing. Every admin address change and every mark/unmark writes an audit entry (actor, old and new address, marked verified, reason) through auditable contract events. The user list gets a filter "Adresse unzustellbar".

**U11 — Out of scope, noted.** Checkout is not gated by `verified` today (the issue assumes it is); this patch does not add such a gate. E-mail uniqueness stays case-sensitive (pre-existing).

## Deliberate behaviour changes

| # | Change | Who notices |
| --- | --- | --- |
| 1 | A marked account counts as unverified everywhere (dashboard, security, password and theme pages redirect to the form) | The 15 affected SXLAN accounts once marked |
| 2 | An admin address change now mails a confirmation link to the new address (or marks it verified on request) and is audited; it used to change the address silently | Operators, affected users |
| 3 | No verification mail is sent to a marked address | Nobody (it bounced) |
