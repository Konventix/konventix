# Identity — Specification

> Stable document. Describes what this module *is*. Task tracking lives in
> `TODO.md`.

## Purpose

Identity owns who a person is *to the platform*: an account, how it proves
itself, and the handful of attributes that belong to the account rather than to
any domain process. It absorbs LanCore's Auth, Profile and Steam-auth domains,
with Steam demoted from a special case to one social login driver among several.
The defining constraint is negative: the User model stays slim. LanCore's User
imported models from thirteen domains and carried thirty methods, which is the
single reason that codebase could not be modularized (lessons-from-lancore #2).
Everything a module wants to know about a person beyond identity, the module
keeps as its own read model.

## Owns

- **User**, deliberately narrow: ULID, display name, email, password hash,
  locale, timezone, account state, typed preference values, and the
  profile-of-record (ADR-0051 §2, ADR-0052, ADR-0064: `username`, `tagline`,
  `status_emoji`, `social_links`, `profile_visibility`,
  `listed_in_attendees`, ADR-0089: `show_seat_publicly`), and the
  deliverability of the address it holds
  (#529: `email_undeliverable_at`, `email_undeliverable_reason`; the reason is
  `hard_bounce`, `soft_bounce_repeated` (#562) or `operator`). Nothing else.
  An account whose address is marked undeliverable is *unverified*
  (`User::hasVerifiedEmail()` is false even when `email_verified_at` is set),
  receives no verification mail, and has to give a new address
  (`User::mustChangeEmail()`); any change of the address other than its case
  ends the state (`User::booted()`), as do `Actions\ClearEmailUndeliverable`
  and the lift of a bounce suppression (`hard_bounce` or `soft_bounce_repeated`). Marking again after a clear is
  a fresh transition and leaves a fresh notice. A lift clears a bounce mark
  whoever set it last, so an `operator` mark made on top of a bounce mark
  is not kept (clear first, then mark).
  Account state is `AccountState::Active`/`Locked`/`Anonymized`/`Merged`;
  `pending` is covered by `email_verified_at` instead of its own state.
  `Anonymized` is written by the `Gdpr/` handler; `Merged` (#81) is written
  by `Actions\MergeUserAccounts` and carries `merged_into_user_id` — see
  that Action's docblock for what an operator-performed merge moves and what
  it deliberately leaves (#285: every module's listener moves its own rows).
- **Authentication**: registration of accounts, login and logout, password
  reset, email verification, remember-me, and lockout after failed attempts.
  Fortify's `LoginResponse` and `TwoFactorLoginResponse` are rebound in
  `boot()` — never `registerBindings()`, since Fortify's own provider binds
  them in `register()`, after every module provider's — so a login with an
  outstanding contract text lands on `policies.required` with
  `url.intended` preserved. They read
  `session('compliance.consent_redirect')` rather than asking Compliance
  directly (#205). A passkey login is the third such path and is rebound the
  same way (`ConsentAwarePasskeyLoginResponse`).
- **Passkeys** (WebAuthn) as a sign-in method beside the password and Steam:
  Fortify's `Features::passkeys()` over `laravel/passkeys`, with this module
  supplying the ULID `Models\Passkey` (`Passkeys::usePasskeyModel()`), the
  `PasskeyUser` contract on User, the list and the add/remove surface on the
  Security settings page (both behind `password.confirm`), the 404-not-403
  refusal for another account's credential, and the account-state check on
  login — a passkey enrolled before a lock does not walk past it. Like a
  linked social identity, a passkey is a row referencing the user, never a
  column on User.
  The **relying party is the request host**, re-set per request by
  `Http\Middleware\BindPasskeyRelyingParty` on Fortify's seven passkey
  routes rather than fixed at boot from `app.url`: one instance answers on
  every brand's domain and on the operator console, and WebAuthn binds a
  credential to the host it was created on. So a passkey is per site — a
  credential made on one brand's domain does not sign in on another's. A
  cross-brand passkey would need one shared registrable domain and is out of
  scope. The browser half is hand-written (`resources/js/lib/webauthn.ts`,
  `webauthnCodec.ts`), with no npm dependency.
- **Social login** behind a `SocialProvider` driver contract. A linked identity
  is a row (`provider`, `provider_user_id`, linked-at) referencing the user —
  never a column on User. Steam and Discord are the drivers (D-IDN-01, amended twice). Which of them a brand offers for sign-up, log-in and linking is the operator's setting with per-brand overrides and configuration defaults (ADR-0082): table `social_provider_settings`, resolver `Social\SocialProviderSettings` (scoped), console page `/admin/settings/sign-in` (Identity group, "Sign-in providers") and a card on the brand page. Provider credentials (Discord's client pair, Steam's optional Web API key) are operator-only, console row before environment, never shown.
- **`RecordBrandMembership`**'s "you already have an account here" notice
  is scoped to the resolved brand's own **operator** (`brands.operator_id`):
  an account is global to the instance — `users` has no `operator_id` —
  so without that join the notice could name another operator's brand on
  this operator's auth page (ADR-0054, #184).
- **Two-factor authentication**: enrolment, confirmation, recovery codes, reset
  by an administrator. A set of recovery codes is **served once** (D-IDP-18):
  Fortify's `GET two-factor.recovery-codes` answers only against a one-time
  grant that `Listeners\MintRecoveryCodesGrant` writes into the session at the
  two moments a fresh set exists — `TwoFactorAuthenticationConfirmed` and
  `RecoveryCodesGenerated` — and that `Http\Middleware\EnsureRecoveryCodesGrant`
  pulls, names the account for and expires after 60 seconds. Everything else
  is 404, not 403: the route simply is not there for a reload, a second tab or
  a later visit. Whoever lost their codes regenerates, which mints a new grant
  and invalidates the old set. The "I saved my recovery codes" checkbox in
  front of the dialog stays what it was, a nudge.
- **Sessions**: the list of a user's active sessions and their revocation,
  read through `Sessions\SessionRepository` so the page does not care which
  driver stores them (D-IDP-17). On `database` that is the `sessions` table
  (`Sessions\ActiveSessions` and two deletes); on `redis` it is a
  per-user index that `Sessions\IndexedRedisSessionHandler` — bound over
  the stock `createRedisDriver()` — writes beside each payload: a meta hash
  per session id (`ip_address`, `user_agent`, `user_id`, `last_activity`)
  and a set per user, both re-expired with `session.lifetime` on every
  write, so expiry needs no garbage collector and no job. On `array`,
  `file` and `cookie` there is nothing to list, and the page says so rather
  than showing an empty list. Sessions from before the handler was deployed
  carry no index entry and appear from their next request onwards; nothing
  backfills them.
  Sessions are brand-scoped, but the scoping mechanism belongs to Platform:
  `ResolveBrand` gives each brand its own session cookie name, so a browser
  only ever carries one brand's session id. Neither store carries a
  `brand_id` (the `sessions` table is Laravel's own, not one this module
  defines), so the list is operator-wide rather than filtered server-side —
  see TODO.md.
- **Account lifecycle**: locking, unlocking, and the anonymization of the
  account's own data when Compliance requests it.
- **The minimal shared Inertia props for the authenticated user**: ULID, display
  name, username, avatar URL, locale, timezone. LanCore serialized `$user->toArray()` —
  address, phone, Steam data — plus every computed permission on every request
  (lessons-from-lancore #5). Anything beyond these six fields is a deferred or
  optional prop supplied by the module that needs it. `timezone` earned its
  place in #243 because every page renders timestamps and none of them should
  have to ask for the zone; `null` means the person reads on their own device's
  clock. `username` joined on 2026-10-14: the top bar shows the handle
  (`@username`, ADR-0065), not the real name.

- **Console sign-in through OIDC** (#534, ADR-0083): the settings row
  `console_oidc_settings` (the console's overrides of
  `identity.console_oidc.*`; only the client secret is encrypted, and it is
  never in a prop), the group -> role mapping `console_oidc_role_mappings` and
  the record of roles OIDC granted, `console_oidc_role_grants`. The console
  identity itself is a `social_identities` row with provider `oidc` and key
  `iss|sub`; brand pages never show or unlink it, it does not count as a way
  into a brand account, and it is never announced to other modules.

### What explicitly does not go on User

This list exists so the god object cannot grow back. None of these are relations
on User; each is a read model in the owning module, keyed by the user's ULID:

- registrations, orders, invoices, carts, payment state — Registration, Commerce
- admissions, badges, check-ins — Admission
- shift assignments, team membership, staffer profile — Staffing
- resource bookings, seat claims — Resources
- tournament participation, match history, game accounts — Competition, GameOps
- achievements, presence, chat state — Community
- billing addresses, phone numbers, VAT identifiers — Commerce, as invoice
  recipient data on the Registration that needed them
- consent records, audit trail, retention state — Compliance
- role and permission grants — per-brand data (ADR-0013)
- notification delivery history and inbox — Messaging

## Does not own

| Nearby concept | Owned by |
|---|---|
| Brands, brand resolution, brand-scoped session configuration | Platform |
| Roles, permission grants, `permissions:sync` | Platform for the per-brand data, each module for its own capability enum (ADR-0013) |
| A participant's access right to an event | Admission — an Admission is a person's access right and may exist without a user account (ADR-0005) |
| The commercial act a person performed | Registration |
| Invoice recipient identity, which may be an organization rather than a person | Commerce |
| Consent, policy acceptance, GDPR orchestration, audit | Compliance — Identity supplies a `Gdpr/` handler for its own tables and nothing more |
| Notification channels, delivery, inbox | Messaging — including *notification preferences* (ADR-0041 revised this line, D-MSG-06): the rows live in Messaging, and Identity's settings navigation links to Messaging's preference page |
| Volunteer profile, skills, availability | Staffing |
| Public profile pages, activity feeds, follower graphs | Community |

## Public contract (events)

Events are the only way other modules may react to this one (ADR-0004).
Payloads carry ULIDs and scalars — never Eloquent models.

No code exists yet. Every row below is a proposal and becomes binding when the
event class lands.

| Event | Emitted when | Payload | Status |
|---|---|---|---|
| `UserRegistered` | An account is created | `user_id`, `brand_id` (the brand it was created *through*, ADR-0016), `email`, `display_name`, `locale`, `registered_at` | implemented |
| `UserEmailVerified` | The email address is confirmed | `user_id`, `verified_at` | proposed |
| `UserProfileUpdated` | Account contact/profile data changes | `user_id`, `email`, `display_name`, `username`, `tagline`, `status_emoji`, `social_links`, `visibility` (ADR-0052), `listed_in_attendees` (ADR-0064 — the opt-in to be named on event attendee lists), `locale`, `updated_at`, `show_seat_publicly` (ADR-0089 — the opt-in to be named, by username, on an event's public seat plan; appended last and defaulting to `false`, so a payload that never heard of it withholds the consent) | implemented |
| `UserPreferencesUpdated` | Typed preference values change (notification preferences are *not* these — they live in Messaging per ADR-0041) | `user_id`, `preference_key`, `value` | proposed |
| `UserAuthenticated` | A login succeeds | `user_id`, `brand_id`, `authenticated_at` | proposed |
| `UserAuthenticationFailed` | A login attempt is rejected | `user_id` or `null`, `brand_id`, `reason_code` | proposed |
| `UserAccountLocked` | The account is locked, manually or by policy (first lock only — re-locking emits nothing) | `user_id`, `reason_code`, `locked_at` | implemented |
| `UserAccountUnlocked` | The lock is lifted | `user_id`, `unlocked_at` | implemented |
| `UserEmailChangedByOperator` | An operator changed an account's address in the console (#529); only when the address actually changes, inside the action's transaction, auditable (`identity.email.changed-by-operator`) | `user_id`, `old_email`, `new_email`, `marked_verified`, `actor_user_id` | implemented |
| `UserEmailMarkedUndeliverable` | The account's address is marked undeliverable (first mark only; auditable `identity.email.marked-undeliverable`) | `user_id`, `reason_code` (`hard_bounce`, `soft_bounce_repeated`, `operator`), `marked_at`, `actor_user_id` (null for the system), `note` (operator text, optional) | implemented |
| `UserEmailUndeliverableCleared` | The mark is lifted without a new address (auditable `identity.email.undeliverable-cleared`); a new address clears it silently | `user_id`, `previous_reason_code`, `cleared_at`, `actor_user_id` | implemented |
| `SocialIdentityLinked` | A social provider identity is attached | `user_id`, `provider`, `provider_user_id` | implemented |
| `SocialIdentityUnlinked` | A social provider identity is detached | `user_id`, `provider` | implemented |
| `SocialIdentityAnnounced` | `identity:announce-social-identities` restates every linked identity for backfill. It is not auditable, and only projections may listen to it (competition design §5.6). | `user_id`, `provider`, `linked_at` | implemented |
| `UserCreatedByOidc` | The console's OIDC sign-in created an account (#534; only with a mapped role); auditable `identity.console-oidc.user-created`, system actor `identity:console-oidc` | `user_id`, `email_verified`, `created_at` | implemented |
| `ConsoleOidcIdentityLinked` | An existing account was linked to the console's identity provider by its verified address (#534); auditable `identity.console-oidc.identity-linked` | `user_id` | implemented |
| `ConsoleOidcIdentityUnlinked` | An operator removed that link on the console user page (#534); auditable `identity.console-oidc.identity-unlinked` | `user_id`, `actor_user_id` | implemented |
| `ConsoleRoleGrantedByOidc` | An OIDC sign-in granted a mapped console role (#534); auditable `identity.console-oidc.role-granted` | `user_id`, `role_id`, `role_name`, `brand_id` | implemented |
| `ConsoleRoleRevokedByOidc` | An OIDC sign-in revoked a role it had granted and no longer maps (#534); auditable `identity.console-oidc.role-revoked` | `user_id`, `role_id`, `role_name`, `brand_id` | implemented |
| `TwoFactorEnabled` | 2FA enrolment is confirmed | `user_id`, `enabled_at` | proposed |
| `TwoFactorDisabled` | 2FA is switched off or reset | `user_id`, `disabled_at` | proposed |
| `UserAnonymized` | Identity's own records for a subject are scrubbed | `user_id`, `anonymized_at` | shipped |
| `AccountsMerged` | An operator merges two accounts belonging to the same person (#81); dispatched inside the merge transaction, auditable (`identity.accounts.merged`) | `surviving_user_id`, `merged_user_id`, `performed_by_user_id`, `merged_at` | shipped |
| `UserCredentialsChanged` | The password was changed or reset, or the holder ended their other sessions (ADR-0096 review L4); Extensibility revokes the person's MCP grants on it | `user_id`, `reason` (`password-changed`, `password-reset`, `other-sessions-revoked`), `changed_at` | shipped |
| `AccountMergeAborted` | A merge rolled back because a concurrent write hit a unique index again on the one retry (#432); dispatched after the rollback, auditable (`identity.accounts.merge-aborted`) | `surviving_user_id`, `merged_user_id`, `performed_by_user_id`, `reason` | shipped |

`UserAnonymized` reports completion of Identity's part of a deletion. It is not
a signal for other modules to delete their data — that fan-out is Compliance's
(ADR-0004).

`AccountsMerged` is dispatched **inside** the merge transaction (#285): every
module that holds a person's rows moves them in its own
`Listeners\Move<Module>DataOnAccountsMerged`, ungated, and a listener that
throws rolls the whole merge back. Each listener writes counts and conflicts
into Platform's `AccountMergeReport`; the console previews the report
(`MergeUserAccounts::preview()`, a dry run in a rolled-back transaction) and
shows it after the merge, and the audit entry carries its counts.
`tests/Feature/AccountMergeCoverageTest.php` holds every module with a GDPR
handler to it. Binding the confirm to the preview is a client-side UX gate
only: the server's `ManageUsers` gate on the merge route is the security
boundary. A merge listener writes its own module's primary tables directly
(a set-based `update`), like a projection listener — it is not an Action and
does not go through `ActionDispatcher` (ADR-0015 conversion; design spec
Part D4).

### Account merge — what moves and what stays

- **Moves:** sign-in methods (social identities and passkeys), brand memberships and role assignments
  (Identity); registrations, waitlist entries, declarations; orders and carts;
  tickets held and bought, claimed links, presence; consents; team
  memberships, interests, eligibility, scores, result reports, game accounts
  and roster snapshots; community participations, presence, mutes, member
  rows, chat lines, read markers; authored news and pages; comments, likes,
  reports, hub access, theme choices, console favourites; notifications, the
  delivery log, push devices, preferences; crew memberships and assignments;
  seat claims and operator-held places; support requests and replies.
- **Conflicts** (one row per person): the survivor's row stays and the
  closed account's goes — memberships on a shared brand also take over the
  closed account's images where the survivor has none, roles end as the
  union, a shared team keeps the captaincy, a second open cart is left on the
  closed account due now for the cart sweep, a second live assignment in a
  shift role is released (and flagged). Two live registrations for one
  event, or two live waitlist entries for one type, are both kept and
  flagged. Every still-usable API token the closed account issued is
  flagged "still active, review".
- **Stays:** every actor and audit column, the audit log, invoices and credit
  notes (ADR-0031), messaging suppressions, data-subject requests (open ones
  are flagged), the closed account's name projections, and API tokens it
  issued (`issued_by_user_id` is an actor column). Protected uploads
  (competition proofs, gallery images, theme fonts) keep their original
  uploader (`media_items.uploaded_by_user_id` is an actor column, design spec
  Part D4): an attached file stays reachable, an unattached upload of the
  closed account can no longer be attached by the survivor. The closed
  account's community profile is deleted with its wall, so `/u/{old}`
  answers 404.

Importing a Steam identifier for a migrated account (the fourth gap #81
named) is a separate, narrower piece of work blocked on #87 and is not
touched here.

### Address change and the console (#529)

An operator's edit of an account's address (`Actions\UpdateUserAccount`) is
confirmed the way a self-service change is: a signed link goes to the new
address, built on the brand host the account belongs to and never the console
host. With "mark as confirmed" ticked the action instead sets
`email_verified_at` and sends nothing. Either way the change is audited as
`identity.email.changed-by-operator`; a save that leaves the address alone
audits and sends nothing, and the flag is ignored.

The Edit page shows the undeliverable mark (header badge and the
"Email delivery" card) and offers mark and clear under the capability
`identity.manage-users`. Marking requires a free-text reason, passed as the
note of `MarkEmailUndeliverable` (code `operator`, so a lifted bounce
suppression never clears it); the audit rows are
`identity.email.marked-undeliverable` (with the note) and
`identity.email.undeliverable-cleared`. The user list filters
`undeliverable=1` and flags each row.

`POST verification.send` for a marked account answers a redirect to
`verification.notice` and sends nothing, instead of Fortify's "link sent"
flash (U3, `RedirectMandatoryEmailChange`). The audit entry holds the old and
the new address in clear text (spec decision U10) until the audit trail's own
retention prunes it, but not beyond an erasure: Compliance's GDPR handler
nulls both addresses when the account is erased (#701).

### Console sign-in through OIDC (#534)

`ConsoleSso\ConsoleOidcSettings` answers every value: a non-null value on
the console's row wins over `identity.console_oidc.*`; the break-glass
list is configuration only. `ConsoleOidcController` runs the
authorization-code flow with PKCE on the console host
(`/auth/oidc/redirect`, `/auth/oidc/callback`); the protocol is
`ConsoleSso\OidcClient` (https only except `APP_ENV=local`; discovery and
JWKS cached an hour, one bounded JWKS refetch on a failed signature). The
account and role decisions are the system-only `Actions\SignInWithConsoleOidc`
and `Actions\SyncConsoleOidcRoles`, dispatched as `identity:console-oidc`:
find by subject, else link by a verified address (only a local account whose
own address is confirmed; otherwise an address conflict), else create only
with a mapped role; grant mapped roles and revoke only recorded grants.
Locked, anonymised and merged accounts are refused; a person whose synced
roles do not open the console is signed out again. No Konventix 2FA or
passkey follows an OIDC sign-in.

"SSO only" (`enabled && enforce`, and the connection configured) refuses
password, passkey, reset and social sign-in on the console host for
addresses off the break-glass list (`Http\Middleware\EnforceConsoleSsoOnly`,
the passkey callback); a discovery failure keeps the password closed for
everyone but the break-glass list. `identity:console-sso:disable`
(`Actions\ResetConsoleOidcSwitches`, actor `identity:console-sso-cli`)
clears the console switches. Saving the group mapping *and* saving the
connection need `ManageConsoleSso` and the platform role-management
capability (`platform.manage-roles`): issuer control is account control, so
the console-SSO capability only works together with role management. A merge
moves the closed account's `console_oidc_role_grants` to the survivor
(`Listeners\MoveIdentityDataOnAccountsMerged`; a collision or a role the
survivor holds by hand drops the moved record). A password reset is refused
for an account holding an `oidc` identity with an unconfirmed address
(`Http\Middleware\RefuseResetForUnvouchedOidcAccount`). Settings and mapping saves are
audited as `identity.console-sso.settings-saved` and
`identity.console-sso.mappings-saved`, the reset as
`identity.console-sso.switches-reset`. The counter
`identity_console_oidc_sign_ins_total{outcome}` (exported as
`konventix_identity_console_oidc_sign_ins_total`) is on the Platform
dashboard.

## Consumes

Events from other modules that this module listens to, and the read models it
maintains from them.

| Event | Owning module | Why |
|---|---|---|
| `DataExportRequested` | Compliance | Identity's `Gdpr/` handler contributes the account, social identities and session history to the export |
| `UserDeletionRequested` | Compliance | Anonymize or erase the account per the requested mode, then emit `UserAnonymized` |
| `BrandArchived` | Platform | Revoke sessions bound to the archived brand |
| `ProfileFieldsResetRequested` | Community | Reset tagline, status emoji, social links, avatar or banner on a moderator's request and announce the result with `UserProfileUpdated` / `BrandMembershipProfileUpdated`; username and display name are never reset. Tagline, status emoji and social links are account-wide, so the reset clears them on every brand; avatar and banner are per brand (the brand named on the event) and need a membership there; delivering the same request twice changes nothing more |
| `RecipientSuppressionAdded` | Messaging | `MarkUndeliverableOnSuppression` (#529): a `mail` suppression with reason `hard_bounce` or `soft_bounce_repeated` (#562, `UndeliverableReason::bounceReasons()`) whose address equals an *active* account's current address, case-insensitively, marks that account undeliverable as `Actor::system('identity:mail-bounce')`. Another channel or reason, a recipient-bound suppression without an address, a locked/merged/anonymized account and an address the account no longer has change nothing. A bounce recorded for one brand marks the account everywhere (accounts are operator-wide) |
| `RecipientSuppressionLifted` | Messaging | `ClearUndeliverableOnSuppressionLifted` (#529): a lifted `mail` suppression clears a `hard_bounce` or `soft_bounce_repeated` mark of the account holding that address; an `operator` mark stays. The event carries no reason, so the stored mark decides. Does not know whether another brand's suppression for the address is still live |

Identity maintains no read models of other modules' data. If it ever needs one,
that is a signal the User model is being asked to grow again.

One read doorway, no model: `Platform\Operators\OperatorSettings::signupsOpen()`
says whether a stranger may create an account right now — the operator's own
switch on the console's Operator settings page and the instance-wide
`SIGNUPS_ENABLED` cap, combined there. `Http\Middleware\EnsureSignupsOpen`
applies it to Fortify's register routes and to the social completion step,
and the login page drops its "Sign up" link on the same answer. Account
creation only: login and every existing account are untouched.

A second doorway, `Platform\Legal\SignupLegalTexts` (#350), which Compliance
binds: signup asks for each required text the brand names, one checkbox per
version, and records the agreement together with the account. In the other
direction Identity binds `Platform\Brands\BrandMemberLookup`, so Compliance's
import grant learns who belongs to a brand without reading
`brand_memberships` itself; and it binds Messaging's
`Contracts\BrandAudience` (`Audience\MembershipBrandAudience`, #354), so an
announcement reaches the brand's active members — placeholder accounts
included, locked, anonymized and merged ones not — without Messaging reading
either table. Its `activeMembersAmong()` narrows a list of ids an
event-based audience produced (Registration's confirmed registrants,
Admission's ticket holders — #102) to the same active members, one chunk at
a time.

## Capabilities

Declared in `src/Enums/Permission.php`. Roles that grant them are per-brand
data, not code (ADR-0013).

Proposed catalogue: `ViewUsers`, `ManageUsers`, `LockUser`, `UnlockUser`,
`ManageSocialProviders`, `ManageConsoleSso` (operator-only,
#534: the Console sign-in page and "Verbindung lösen"). Acting on one's own account is a
policy question, not a capability.

**The console's account page (#800).** It shows everything about an account inside the viewer's reach (`UserAccountDetailReader`: profile of record, preferences, sign-in and security, linked accounts, and one counted line per module that owns records of the person, through Platform's `AccountFootprints` registry and each module's `AccountFootprintSource`, read via that module's own Query) and never a secret (no password hash, two-factor secret, recovery codes, token or session id). Its operations are Actions with one capability each, all operator-only, each audited as `identity.account.*`: `EditUserProfile` (`UpdateUserProfileFields`, `profile-edited`), `ResendUserVerification` (`verification-resent`), `VerifyUserEmail` (`MarkUserEmailVerified`, `email-marked-verified`), `SendUserPasswordReset` (`password-reset-sent`), `ResetUserTwoFactor` (`two-factor-reset`), `RemoveUserPasskey` (`passkey-removed`), `UnlinkUserSocialAccount` (`social-account-unlinked`, keeps the last-way-in guard of `UnlinkSocialIdentity`), `RevokeUserSessions` (`RevokeAllUserSessions`, `sessions-revoked`). The ones that lower an account's protection or confirm an address (verified mark, two-factor reset, passkey removal, social unlink) keep the reach rule of an address change (`ActsOnAccounts::tokenMayActOnAccount`). A merged or anonymized account takes none of them. Roles are given and taken away on the same page through Platform's `AssignRoleToUser` and `RevokeRoleFromUser` and its `RolesQuery` finder (`UserRoleAdminController`), so every rule of Konsole › Rollen applies unchanged: `platform.manage-roles`, a team in the viewer's reach, only a role whose capabilities the viewer holds, the last holder of the operator's admin role stays.

`ManageSocialProviders` (operator-only) gates `SaveSocialProviderSettings` and `SaveBrandSocialProviderOverrides` and the read `SocialProviderSettingsQuery` (#533) — written in the ADR-0015 standard ahead of Identity's conversion.

## Authorization

Every write is an authorizing Action (ADR-0015, step 5, 0.32.0): the person's own settings through Actions only the account holder may run (`UpdateOwnProfile`, `UpdateOwnPassword`, `DeleteOwnAccount`, the session, passkey, address, image and provider Actions); the console's account operations through `ActsOnAccounts`, whose reach test (#370) is one SQL constraint (`Concerns\ScopesAccounts`) the list and the finders share; the merge preview is `PreviewAccountMerge`. Guest paths run as `identity:social-sign-in` and `identity:social-signup`; the moderation reset as `identity:profile-fields-reset`. Fortify's contract classes live in `Fortify\`. The app-wide guard (`tests/Unit/ArchitectureTest.php`) walks every module, this one included; there is no module list.

Dashboard: `identity.new-members` (community zone; `NewMembersQuery`, capability `identity.view-users`), a count-trend card of new brand members per bucket on Platform's shared `CountsTrendCard`.

## Mail

ADR-0048 point 5: `User::sendEmailVerificationNotification()` and
`sendPasswordResetNotification()` override the two hooks Laravel's own
`MustVerifyEmail`/`CanResetPassword` contracts call, replacing the stock
`Illuminate\Auth\Notifications\*` sends with `Mail\AuthMailer`, so both
carry the brand's sender identity and branded layout and leave a
delivery-log row instead of going out through Laravel's default mailer.
Laravel still generates and validates the signed link/hashed token; only
delivery moves. `identity.verify-email` and `identity.password-reset` are
contractual — no topic, only the suppression list applies; `identity.welcome`
is the one key with a topic, following the first verification.

#648: an address change is not a sign-up. `users.email_first_verified_at`
records when the account first had a confirmed address (stamped once by
`User::booted()`'s saving hook, backfilled from `email_verified_at`). While
it is set, the confirmation link goes out as `identity.verify-email-change`
("your address was changed, confirm the new one", naming the brand) — from
the profile form, the console, the mandatory change and the resend button
alike — and following it sends `identity.email-changed` instead of the
welcome. Both are contractual (no topic). `SendWelcomeOnVerified` tells the
first confirmation from a later one by `wasChanged('email_first_verified_at')`
on the instance Fortify just saved, falling back to "the stamp predates
`email_verified_at`" (its docblock has the rule).

| Key | Trigger | Recipient | Topic |
|---|---|---|---|
| `identity.verify-email` | `User::sendEmailVerificationNotification()`, called by Laravel's own `Registered` handling (registration) and the `verification.send` resend route, for an account that has never had a confirmed address | The account, by id + explicit email/locale (independent of Messaging's recipient projection, which may not exist yet at registration time) | — |
| `identity.password-reset` | `User::sendPasswordResetNotification($token)`, called by Fortify's password-reset-link flow | The account, by id + explicit email/locale | — |
| `identity.verify-email-change` | Same as `identity.verify-email`, for an account with `email_first_verified_at` set: a changed address (#648) | The account, by id + explicit email/locale; urgent | — |
| `identity.welcome` | `Listeners\SendWelcomeOnVerified` on `Illuminate\Auth\Events\Verified`, the account's first confirmation only | The account, by id + explicit email/locale | `identity.welcome` |
| `identity.email-changed` | `Listeners\SendWelcomeOnVerified` on `Verified` when a changed address was confirmed (#648); links the profile settings on the brand host when the brand has one | The account, by id + explicit email/locale | — |
| `identity.email-undeliverable` | `AuthMailer::sendEmailUndeliverableNotice()`, called by `Actions\MarkEmailUndeliverable` on the transition unmarked -> marked | The account, in-app only, urgent, not suppressible; links `verification.notice` | `identity.email-undeliverable` |

`AuthMailer::resolveBrandId()` prefers the ambient `BrandContext` (the
request the link was issued or followed from) and falls back to the
account's earliest `BrandMembership` when there is none (console/queue
context); a user with neither is skipped with a `Log::warning` rather than
guessed at, the `PromoteFromWaitlist::notify()` shape. The verification URL
is built exactly as Laravel's own `VerifyEmail::verificationUrl()` —
`URL::temporarySignedRoute(..., absolute: true)`, never a relative path with
a brand base prepended, because a signed route's signature is checked
against the exact absolute URL it is later requested at. The one exception
is a send from the operator console host (#529, an operator changing an
address): there the URL is signed against the brand's origin
(`URL::forceRootUrl($brandBase)` around the signing) and the send runs
inside that brand, so the link opens and validates on the brand host.
The welcome mail's `shopUrl` is set once the brand has a published product
(ADR-0080: the shop is on every brand, no feature check).

## Activation

Kernel module. Always active for every brand and not gateable: its provider sets
`$gateable = false` and its routes carry no `ensure-module` middleware. There is
no configuration of the system in which authentication is optional. Which social
login drivers a brand offers is the operator's setting with per-brand overrides (ADR-0082), not module activation.

The settings page exposes a `settings.profile` UI slot; modules contribute to it
without Identity knowing them.

## Open questions

- ~~Is an account global across the operator's brands, or per brand?~~
  **Settled by ADR-0016:** one `users` row per human across the operator
  (global unique email); per-brand first-seen, roles and preferences live in
  `brand_memberships`. `UserRegistered.brand_id` names the brand the account
  was created through, not an owner.
- ~~Does a person who only ever used brand A have any presence on brand B —
  in lists, on profile pages, in consents, in sends?~~ **Settled by
  ADR-0054:** presence is the membership. An account with no
  `brand_memberships` row on a brand has nothing shown and nothing sent
  there; the account itself is named on every auth surface together with the
  operator's other brands (#184), and a duplicate registration is answered
  as ADR-0016 requires, with the explanatory mail (#18).
- Can a person exist as a registrant without ever holding an account (guest
  registration)? ADR-0005 separates Registration from Admission, which suggests
  yes — and then Compliance needs a subject identity that is not a user ULID.
  **Decision log Round 5 (D-REG-08): deferred — Phase 1 registrants must hold
  an account. Reopen with its own ADR when guest registration is scheduled.**
- ~~Does anonymization keep a tombstone row so foreign ULID references stay
  resolvable, or delete the row and leave dangling references that modules
  must tolerate?~~ **Decision log Round 6 (D-BATCH):** anonymize with a
  tombstone row surviving, so foreign ULID references (an `Admission.holder_
  user_id`, a `StafferProfile`'s user reference, and so on) stay resolvable.
  Mirrors Compliance's own settled deletion-default question.
- ~~Which social drivers ship at release, and does a non-gaming brand ever
  need Steam at all? **Still open** — untouched by the Round 6 gate review.~~
  **Decision log Round 7 (D-IDN-01), amended 2026-08-19:** **Steam only** at
  release, via Socialite behind the `SocialProvider` contract; ordinary
  email/password signup is the other way in. Google and Discord are dropped
  rather than deferred. Steam being OpenID 2.0 means no per-brand credentials
  are needed at all, and `users.password` is nullable because an account
  created this way has none. **Amended again 2026-10-19 (#533, ADR-0082):** Discord is back beside Steam; Google stays dropped; every provider is switchable for sign-up, log-in and linking.
- ~~Where the role-assignment screen lives, since it touches both a Platform
  role and an Identity user (mirrored in Platform's open questions).~~
  **Decision log Round 6 (D-BATCH):** Platform owns the role-assignment
  screen; it references the Identity user by ULID.
