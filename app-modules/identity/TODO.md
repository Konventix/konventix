# Identity — TODO

> Living document. Update it in the same PR that changes the code: check off
> what you completed, add follow-ups you discovered. Do not generate status
> dashboards, percentages, or summary tables here.

## Next

Phase 1 needs only enough of Identity for a registration flow to have a logged-in
person behind it. The value here is in what is left out.

- [x] Extend the User migration with the remaining slim account fields
      (locale, timezone, account state, typed preferences) — the model and
      ULID key exist, the columns beyond name/email/password do not.
- [x] `Data` objects for every auth form so validation, Inertia props and the
      generated TypeScript types come from one place (ADR-0009). The pipeline
      exists now (`composer types:generate`); the auth forms still use classic
      FormRequests.
      Done for register, profile update, and password update
      (`RegisterData`, `ProfileUpdateData`, `PasswordUpdateData`).
      `ProfileDeleteRequest` and `TwoFactorAuthenticationRequest` are left as
      FormRequests — a delete confirmation and a stateless 2FA-state gate are
      not really "forms" in the ADR-0009 sense, and Fortify's own contract for
      the latter (`InteractsWithTwoFactorState`) expects a FormRequest.
- [x] Minimal shared Inertia props: ULID, display name, avatar URL, locale.
      Nothing computed, nothing eager-loaded, no permission map
      (lessons-from-lancore #5).
      Done with slice 25 (v0.4.0): `auth.user` in
      `App\Http\Middleware\HandleInertiaRequests` (host-level, out of this
      module's file scope) shares exactly the promised fields, the avatar URL
      resolved through `AvatarUrlResolver`. Five since #243, which added
      `timezone`.
- [x] Console: show, set and clear the "address undeliverable" mark; an operator address change mails a confirmation link on the brand host (or marks the address verified) and is audited; user-list filter (#529).
- [x] Convert the console user actions (UpdateUserAccount, LockUserAccount, …) and the controller to ADR-0015 with the rest of Identity (0.32.0, step 5); #529 left them in the current style on purpose.
- [x] Discord as a second social driver, and sign-up / log-in / link switches per provider with configuration defaults, operator settings and brand overrides; console page and brand card; Competition's linked-provider rule accepts Discord (#533, ADR-0082).
- [ ] A sign-in outcome counter per provider (`identity_social_sign_ins_total{provider,outcome}`) with a panel — a Discord outage today shows only as refusals people report (#533 R13; ADR-0059).
- [ ] Copy a linked Discord avatar into the brand membership the way Steam's can be (`CopySteamAvatar`); out of scope for #533.
- [x] Console sign-in through OIDC (#534, ADR-0083): PKCE flow on the console
      host, account creation only with a mapped role, group -> role sync that
      owns only its grants, "SSO only" with a configured break-glass list and
      `identity:console-sso:disable`, the Console sign-in page (Identity
      sidebar group), read-only identity with "Verbindung lösen" on the user
      page.
- [ ] Re-check OIDC grants on a schedule through the identity provider
      (#534 spec §5, "optional later"); today a revocation waits for the
      person's next OIDC sign-in.
- [ ] RP-initiated logout from the console (#534 spec §10, out of scope in
      0.30.0).
- [ ] A break-glass reset mail is not sent for an account without brand
      membership on a multi-brand instance (#534); the CLI is the way out.

## Backlog

- [x] `SocialProvider` driver contract plus a `social_identities` table.
      Steam was the only driver until #533 added Discord (D-IDN-01,
      amended 2026-08-19 and 2026-10-19), so the "prove it is not Steam-shaped"
      half of this item could not be discharged the way it was written. The
      contract is instead modelled on the *hardest* case: it returns an
      identity rather than a user, its email is nullable because Steam asserts
      none, and it carries no notion of scopes or tokens. An OAuth2 driver fits
      inside that without widening it. The registry is also the route's
      whitelist, so an unregistered `{provider}` 404s before reaching Socialite.

      Worth knowing, because it looks arbitrary otherwise: `users.password` is
      now nullable (a Steam-first account genuinely has none, and a placeholder
      hash would be a lie every later check had to decode), and the callback
      decides the signed-in case *before* the identity-known case — otherwise
      connecting somebody else's Steam account silently switches your session
      into theirs.

- [ ] Unlinking a provider is not re-authenticated. `password.confirm` was the
      obvious gate and is the wrong one: a Steam-only account has no password
      to confirm, so the middleware would dead-end the screen for precisely the
      accounts social login creates. What protects the account today is the
      lockout guard — the last way in cannot be removed at all. The right
      confirmation is a fresh round-trip through the provider, which needs a
      "re-authenticate, do not link" mode on the callback.

- [ ] No preview of what a social signup will be called before it exists: the
      display name is asked for, and a deployment with no Steam Web API key has
      no suggestion to prefill it with. Harmless, but the reason the field
      looks empty in dev is worth knowing.

- [ ] A social signup naming an email that already exists is refused with an
      ordinary "already taken" error rather than being offered a link. That is
      deliberate — Steam asserts no address, so linking on a typed match would
      be account takeover by typing — but it inherits the ADR-0016 disclosure
      gap recorded below: the refusal reveals the address is in use. Both are
      closed by the same fix.
- [x] Two-factor enrolment, recovery codes, and the active session list with
      revocation. `Features::twoFactorAuthentication(['confirm' => true,
      'confirmPassword' => true])`; enrolment/confirm/disable/recovery-codes
      run through Fortify's own routes and controllers, this module supplies
      the `User` traits, the view callbacks, and the settings-page UI
      (`TwoFactorAuthentication.vue`). Administrative reset (an operator
      resetting *someone else's* 2FA) is not built — that needs the
      capability catalogue below first, since it is not a self-service action.
- [ ] Capability catalogue in `src/Enums/Permission.php`, policies for user
      administration, and the user administration screens registered with
      Platform's navigation registry.
- [x] `src/Gdpr/IdentityGdprHandler`: exports the account, brand memberships
      and session history; anonymizes with a tombstone and emits
      `UserAnonymized`. `AccountState::Anonymized` landed with it and
      `AuthenticateUser` refuses it. Social identities join the export when
      social login lands (slice 15).
      Deletion is now operator-wide (ADR-0050), so the handler deletes all
      memberships and anonymizes once, not conditionally per brand.
      Slice 25 tail (ADR-0051 §9): the four profile-of-record fields
      (`username`, `tagline`, `status_emoji`, `social_links`) join the export
      and are tombstoned with the account — `username` becomes
      `deleted-<ulid>`, unique and meaningless because the column is NOT NULL
      and the freed handle must not resolve to someone else's page. The
      memberships map carries `avatar_media_id`/`banner_media_id`, and a
      deletion releases their `MediaUsage` rows before the membership rows go.
      `MediaLibrary` is resolved at call time, never captured at boot
      (.ai/rules/providers.md). `tests/SocialIdentityTest.php` (Task 10 cases)
      and Compliance's `GdprSweepTest`.
- [ ] ADR-0054 §6, still open (was called "GitLab #18, Phase 2" while the
      enumeration gap below was open too — that half is now closed, this one
      is not): the notice mail a duplicate registration/signup sends
      (`identity.registration-attempt`, below) does not yet name the
      operator or the brand the account was first used on — it is where a
      person with two brands would learn they have one account. The sign-up
      page half of this point is done (#241, `OperatorPresenceNotice`); the
      mail half is what remains.
- [ ] "Leave brand B, keep the account" has no path (ADR-0054 consequences):
      deletion spans the operator (ADR-0050), and nothing removes a single
      membership with its brand-scoped rows. Not a go-live concern; design
      it when a person asks for it.
- [ ] The session list on the Security page has no way to scope to "this
      brand's sessions" — the `sessions` table carries no `brand_id` column
      (Laravel's own table), so `Sessions\ActiveSessions` lists every
      session for the account across every brand it has logged into. The UI
      copy says "sessions on this brand" per the task brief that added it, but
      nothing enforces that today. Revisit if a brand-scoped list turns out to
      matter (e.g. a `brand_id` column populated from `BrandContext` when the
      row is written, or filtering by decoding `payload`).
- [ ] `Fortify\AuthenticateUser` (the `Fortify::authenticateUsing` override
      that enforces `AccountState::Locked`) bypasses
      `EloquentUserProvider::rehashPasswordIfRequired()`, so a login through
      this path never upgrades an old password hash. Low priority — the
      default provider already covers `Features::resetPasswords()` and manual
      password changes.

- [x] Cross-module data move for `AccountsMerged` (#81, #285): done in #285
      (0.21.0) — one `Move<Module>DataOnAccountsMerged` listener per module,
      the report, the preview and the audit entry; brand memberships on a
      shared brand keep the survivor's row with images filled and the union
      of roles; the acknowledgement checkbox is gone.
- [ ] Self-service account merging (a person proving control of both
      accounts, e.g. an emailed confirmation to the other address) was the
      first design considered for #81 and is still the right shape for a
      person to request on their own — this slice built the operator-console
      version instead (`MergeUserAccounts`'s docblock has the full
      reasoning). Worth reconsidering now that the cross-module data move
      exists (#285), since a self-service merge that cannot honestly say "your
      history moved too" is not much of an improvement on asking support.
- [ ] Importing Steam identifiers from the LanCore migration is blocked on
      #87 and untouched by #81 — a migrated account still gets recognised by
      Steam only after it first signs in that way, same as before.

## Done

- [x] Undeliverable addresses (#529, 0.29.1): `users.email_undeliverable_at` /
      `_reason`, `User::mustChangeEmail()`, a marked account counts as
      unverified, one `saving` hook clears the mark on any address change,
      `MarkEmailUndeliverable` / `ClearEmailUndeliverable` (ADR-0015 style
      already) with auditable contract events and one in-app notice per
      transition, GDPR columns, and the inflow from Messaging's
      `RecipientSuppressionAdded` / `Lifted`. The login redirect, the address
      form variant and the console follow in the same release.
      Follow-ups: the automatic bounce inflow (IMAP / provider webhook,
      ADR-0041 point 4), the suppression-list screen, soft bounces, a
      security mail to the old address.
- [x] A visible "already linked" error for Steam, and recovery codes shown
      once (bugfix round 2026-09-21, Task 13). `LinkSocialIdentity` already
      refused a Steam account linked elsewhere and the callback redirected
      with a `provider` error, but `LinkedAccounts.vue` rendered that error
      only inside the disconnect form of an already-linked provider — never,
      for the person it was meant for. The page now reads
      `page.props.errors.provider` and shows it as a `role="alert"` above
      the list. The refusal names the holder by profile-of-record
      `username` (`SocialIdentityAlreadyLinked::forUsername()`; its docblock
      records why that is not a disclosure: the person is signed into that
      Steam account in this very browser — never display name or Steam
      persona), and a second Steam identity on the same account gets its
      own typed refusal (`providerAlreadyConnected()`, "disconnect the
      connected Steam account first") instead of dying on the
      `(user_id, provider)` unique index with a 500. Self-service merging
      stays rejected (operator-only, #81). Two-factor:
      `TwoFactorAuthentication.vue` no longer fetches the recovery codes on
      every visit of the security page nor lists them permanently; they
      appear exactly once — right after confirmation (read off the
      `enabled` prop flipping, since the confirm form is unmounted by that
      flip and Vue drops an emit from an unmounted component) or after
      regeneration — in `RecoveryCodesDialog.vue`, non-dismissible, with a
      required "I saved my recovery codes" checkbox gating Done
      (`recoveryCodesReveal.ts`, vitest). Fortify's GET route for the codes
      stays: the checkbox is a nudge, not a new security boundary.
      `tests/SocialLoginTest.php`, `tests/LinkedAccountsTest.php`,
      `tests/TwoFactorAuthenticationTest.php`. Trap found on the way, worth
      a `.ai/rules/tests.md` entry: with `session.serialization = json`,
      `assertSessionHasErrors()` before a follow-up `$this->get()` starts
      the store from the test and marshals `errors` into a `ViewErrorBag`
      object, which the next request's own `marshalErrorBag()` iterates
      into an empty bag — fetch the page first, assert the session after.
      Follow-up: the "already linked" copy says "sign in there to
      disconnect it first"; once a "re-authenticate, do not link" callback
      mode exists (Backlog above), that step could become a one-click move.

- [x] The attendee-list opt-in (bugfix round 2026-09-21, Task 15,
      ADR-0064): `users.listed_in_attendees` (default false) joins the
      profile-of-record, set by one checkbox on `settings/Profile.vue`
      ("List me as an attendee on event pages I am registered for"),
      exported by the GDPR handler and reset on anonymization.
      `UserProfileUpdated` widened with `listedInAttendees` at every
      dispatch site and every hand-built test payload across modules;
      `identity:replay-profiles` carries it, which is how Registration's
      registrants learn it after deploy.

- [x] The seat-plan names opt-in (F2c, D-RES-08, ADR-0089):
      `users.show_seat_publicly` (default false) beside `listed_in_attendees`
      — a separate consent, because a place says *where* somebody will be —
      set by one checkbox in `components/ProfileDisclosureFields.vue` on
      `settings/Profile.vue` ("Show my username on the seating plan"),
      exported by the GDPR handler and reset on anonymization.
      `UserProfileUpdated` gained `showSeatPublicly` as its last parameter
      with a default of `false` (a consent a hand-built payload does not
      mention is withheld, and the parallel slices' test payloads keep
      working); every dispatch site in this module passes it, pinned by
      `SeatNameOptInTest`, and `identity:replay-profiles` carries it.
      Resources projects it (`resource_seat_people`); nothing needs a
      backfill because the column starts false for everybody.

- [x] A Steam-only account can set its first password (bugfix round
      2026-09-21, Task 5). `PasswordUpdateData` demanded `current_password`
      unconditionally, which no account with a null hash could satisfy —
      and `LinkedAccounts.vue` sends exactly those accounts to that form.
      `PasswordValidationRules::currentPasswordRulesFor()` answers
      `missing` for an account without a password and the full check for
      everyone else; `SecurityController::edit()` shares `hasPassword`, and
      `Security.vue` hides the current-password field and titles the card
      "Set password". Second half of the same report: Fortify's
      `password.reset`/`password.update` were `guest:web`, so a signed-in
      person opening the mail link landed on the dashboard;
      `throttleUnhookedFortifyRoutes()` now strips that guard (the token
      plus the address is the credential, `NewPasswordController` never
      reads the session). The `verified` gate on `settings/security` stays
      on purpose: an account with a placeholder address sets a real one
      first (#293), and `EmailVerificationBanner` tells it so on every
      page. `tests/Feature/Settings/SecurityTest.php`,
      `tests/Feature/Auth/PasswordResetTest.php`, `tests/SocialSignupTest.php`
      (Steam signup, set password, sign in with e-mail and password).

- [x] A "Sign in with Steam" button on the login page (#81) — Steam sign-in
      used to start only from `LinkedAccounts.vue`, reachable only after
      signing in some other way, which was backwards for a deployment where
      most migrated accounts sign in *by* Steam. The link carries the login
      form's own remember tick through the redirect exactly as this note
      specified.
- [x] An operator-performed account merge (#81, `Actions\MergeUserAccounts`)
      for the duplicate a migrated account gets if it signs in with Steam
      before ever being recognised — a password account and a Steam-only
      account that both belong to the same person. See the Backlog entries
      above for what it deliberately leaves undone.
- [x] Preview before an irreversible merge (#285, replaces #81's
      "history stays behind" acknowledgement): `MergeUserAccounts::preview()`
      runs the merge in a transaction it rolls back, the console card lists
      what would move and where the two accounts collide, and the merge
      button unlocks only for the previewed address. After the merge the
      same list shows what moved.
- [x] An unconfirmed address is now prompted for everywhere, not only on the
      handful of pages the `verified` route middleware already gates (#81):
      `emailVerified`, a new shared Inertia prop kept off `auth.user` (its
      shape stays fixed at five fields), and `EmailVerificationBanner.vue` in
      `AppTopbarLayout.vue`. Most Steam signups hit this from their very
      first page, since Steam asserts no address for Fortify to have
      verified in the first place.

- [x] ADR-0016 email-enumeration gap closed (GitLab #18) on all three paths
      the issue named: registration (`register.store`), the forgot-password
      request (`password.email`), and the Steam signup completion
      (`auth/{provider}/complete`). None of the three tells a requester an
      address is already in use.
      Registration and Steam signup share the shape: `RegisterData`/
      `CompleteSocialSignupData` validate the address's format only
      (`ProfileValidationRules::emailFormatRules()`, no `Rule::unique`), and
      `Fortify\CreateNewUser`/`Actions\CompleteSocialSignup` answer the
      "does this address already exist" question themselves — a real
      account for a new address, `null` for a duplicate, and a notice mail
      (`AuthMailer::sendRegistrationAttemptNotice()`,
      `identity.registration-attempt`) to the *existing* account either
      way, offering the ordinary forgot-password form rather than a token
      this class minted itself. `null` had nowhere to go through Fortify's
      stock `RegisteredUserController` (it unconditionally logs in whatever
      `CreatesNewUsers::create()` returns), so `register.store` now answers
      through this module's own `Http\Controllers\
      AccountRegistrationController` instead —
      `IdentityServiceProvider::throttleUnhookedFortifyRoutes()` swaps the
      route's action onto it post-boot, the same "walk `Route::getRoutes()`
      in a `booted()` callback" trick that method already used for
      middleware, so the route's name, URI and throttling are untouched and
      `Features::registration()` stays enabled (tests gate on it).
      `SocialAuthController::store()` needed no such replacement — it was
      already this module's own controller — just to skip `Auth::login()`
      on `null` and answer with the same redirect either way.
      Password reset needed no Action changes at all: Fortify's own
      `PasswordResetLinkController` already calls a broker whose
      `INVALID_USER` and `RESET_LINK_SENT` differ only in which response
      contract gets built, so `Http\Responses\GenericPasswordResetLinkResponse`
      binds to *both* (`IdentityServiceProvider::configureFortifyResponses()`)
      and answers the same message regardless — no controller or route
      changed.
      Timing: `Illuminate\Auth\Passwords\PasswordBroker::sendResetLink()`
      already wraps its whole body in a fixed-floor `Illuminate\Support\
      Timebox` (its own, pre-existing behaviour — nothing added here), which
      is what password reset relies on. Registration and Steam signup had no
      such floor — a real signup hashes a password (registration) or writes
      a second row and fires two more events (both) that a duplicate never
      pays for — so `CreateNewUser`/`CompleteSocialSignup` each wrap their
      branch decision in the same `Timebox`, 200ms, matching the broker's
      own default rather than inventing a second number.
      `tests/EmailEnumerationTest.php` compares each duplicate branch
      directly against a genuine one made in the same test (status code,
      redirect target, session status message) rather than against a
      hard-coded expectation. `tests/RegistrationTest.php` and
      `tests/SocialSignupTest.php` carry the path-specific shape (no account
      created, existing one untouched beyond the mail).
- [x] Signups can be closed (hotfix 2026-09-13): `EnsureSignupsOpen` on
      Fortify's `register`/`register.store` (wrapped on in
      `throttleUnhookedFortifyRoutes()`, like the limiters) and as the
      `signups-open` alias on the social completion routes; the answer is
      Platform's `OperatorSettings::signupsOpen()` — the operator's switch
      (console, Operator settings, "Let visitors create accounts") under the
      instance cap `SIGNUPS_ENABLED` (config/platform.php). A closed door
      redirects to login with a message rather than 403ing, and the login
      page drops its "Sign up" link (`canRegister`). Not a Fortify feature
      toggle: `Features::registration()` is read at boot and cannot follow a
      row. `SignupGateTest` covers both entrances, the cap and login staying
      open.

- [x] `RecordBrandMembership` resolves `BrandContext` at call time (#142). Under
      Octane the event dispatcher builds listeners from the worker's base
      application, so the constructor-injected context was always empty and no
      membership was ever written on the dev cluster. First contact stays
      registration or login (a session from before the fix needs one fresh
      login per brand): treating every authenticated request as contact would
      make "signed-in non-member" impossible, which the ADR-0052 gate and its
      tests rely on. `tests/BrandMembershipTest.php` reproduces the Octane case
      with a cloned container; rule recorded in `.ai/rules/listeners.md`.
- [x] Registration asks for the username (#143, ADR-0051 §3 amended):
      `RegisterData` and `CompleteSocialSignupData` require it under the shared
      `ProfileValidationRules::usernameRules()`; `UsernameGenerator` stays for
      factories, seeders and the backfill. Username and social-link validation
      messages now say what shape is expected, and the profile form carries a
      hint per platform (#110).
- [x] The status emoji is picked, not typed: `StatusEmojiField` opens a
      lazily loaded `vue3-emoji-picker` in a popover (#110, 0.21.0), and the
      page renders `settings.profile` slot contributions (Community's link to the
      own profile and block notice).
<!-- Move completed items here with the PR that finished them. -->

- [x] ADR-0048 point 5: verification, password reset and the welcome that
      follows the first verification go through Messaging instead of
      Laravel's stock `Illuminate\Auth\Notifications\*` — `Mail\AuthMailer`
      (`sendVerification`/`sendPasswordReset`/`sendWelcome`), `User`
      overrides of `sendEmailVerificationNotification()` /
      `sendPasswordResetNotification()`, `Listeners\SendWelcomeOnVerified`
      on `Illuminate\Auth\Events\Verified`, three templates (`identity.
      verify-email`, `identity.password-reset`, `identity.welcome`) and the
      `identity.welcome` topic. Closes Messaging's own "wire a real caller"
      TODO item — the first non-Registration/Commerce module to call
      `SendMessage`. Along the way, found and fixed a real duplicate send:
      `Registered => SendEmailVerificationNotification` was registered both
      explicitly here and — always, unconditionally, for every Laravel
      11+/12+/13 app built on `Application::configure()` — by the
      framework's own base `EventServiceProvider` (`->withEvents()` is
      chained by default); every registration was quietly sending two
      verification mails. `AuthMailTest.php`, `IdentityServiceProvider`'s
      `registerListeners()` docblock has the detail. The verification URL
      is built exactly like Laravel's own `VerifyEmail::verificationUrl()` —
      absolute against the ambient request, never `BrandUrl`-prefixed, since
      that would sign a relative path and break validation against the
      later absolute request.

- [x] Steam remembers only when asked (WP194 §3.2). Both `Auth::login()`
      calls in `SocialAuthController` (`store()` for a fresh signup,
      `logIn()` for a recognised identity) unconditionally passed
      `remember: true` — every Steam sign-in got a persistent cookie whether
      or not the person asked for one, which a checkbox-free "remember me"
      is not. `redirect()` now stashes the redirect's `remember` query flag
      in the session before handing off to the provider, since nothing else
      survives the round trip to Steam and back; both login calls pull it
      back out (default `false`) and it is gone from the session either way.
      `tests/SocialLoginTest.php`.

- [x] The user list defaults its brand filter from the console selection,
      cleared per list with `brand=all`. Accounts are operator-global
      (ADR-0016), so the filter narrows through `BrandMembership` rather than
      through the account itself.

- [x] Profile replay command (`identity:replay-profiles {--chunk=500}`):
      re-emits `UserProfileUpdated` for every account with the row's current
      values, chunked, idempotent because every consumer upserts. Closes the
      gap Messaging's recipients and Content's authors both had — neither
      saw an account created before its projection existed — and is what
      ADR-0004 promised the read models could always be rebuilt from.

- [x] Auth and settings pages were rendering with **no layout at all**, and
      had been since layout props arrived: `defineOptions({ layout: { ... } })`
      declares props for the layout, not a layout, so `app.ts`'s
      "assign a layout when the page declares none" test never matched them.
      Fixed at the resolver — `createInertiaApp({ layout })` is Inertia's own
      default-layout hook and merges those props into the layout it picks.
      Guarded by `SettingsLayoutTest`, which asserts against rendered HTML
      because the failure is invisible in the Inertia props: right status,
      right component, no shell.

- [x] `/settings` is a page rather than a redirect into the profile form: an
      account hub listing every section with what it covers, reached from the
      topbar's Account menu. The section list moved to
      `resources/js/lib/settingsSections.ts`, so the hub and the sub-navigation
      beside every settings page read one list instead of two copies.

- [x] Account scope settled — no new ADR needed: ADR-0016 already decided one
      account across the operator's brands. SPEC.md updated to say so.
- [x] `brand_memberships` (ADR-0016): model, migration, factory, and the
      `RecordBrandMembership` listener on `Login`/`Registered` — first contact
      with a brand writes the row, later contacts never touch it. Brand-scoped
      via `BelongsToBrand`.
- [x] Authentication flows run against the resolved brand context with
      brand-scoped session cookies (Platform's ResolveBrand supplies both);
      cross-module import boundaries are enforced by the root architecture
      test for every module including Identity.
- [x] Registration, email verification, and 2FA challenge login
      (`Features::registration()`, `Features::emailVerification()`,
      `Features::twoFactorAuthentication()`), `CreateNewUser`
      (`Fortify::createUsersUsing`), the Fortify view callbacks
      (register/verify-email/two-factor-challenge/confirm-password), and the
      `Register.vue`/`VerifyEmail.vue`/`TwoFactorChallenge.vue`/
      `ConfirmPassword.vue` pages.
- [x] Account state (`AccountState::Active`/`Locked`) enforced at login via
      `Fortify::authenticateUsing` (`Fortify\AuthenticateUser`) — a locked
      account fails authentication even with the correct password, on both
      the plain and two-factor-redirect login paths.
- [x] Session list + revocation on the Security settings page:
      `Models\Session` (a model over Laravel's own `sessions` table, not a
      module-owned table — see its docblock for why it is exempt from
      ADR-0014's ULID-key rule), `Sessions\ActiveSessions`,
      `SessionController` (`sessions.destroy` behind `password.confirm`,
      `sessions.destroy-others` a direct delete), `SessionList.vue`.

- [x] The session list is honest about what it knows (bugfix round
      2026-09-21). `ActiveSessions` lists only rows the session handler
      still honours (`last_activity` within `session.lifetime`) — before, every
      row ever written stayed listed with a "Revoke" button that acted on
      nothing. `SessionData.device` is a readable line from the in-house
      `Support\UserAgent` reader ("Chrome on Windows", "Unknown device");
      the raw header stays as the tooltip. The IP address is labelled as an
      address: nothing resolves it to a place, so the page promises no
      "location". `SecurityController` passes `sessionsAvailable`
      (`session.driver === 'database'`) and the page says so when the list
      cannot exist. Settings pages show their breadcrumb trail again —
      `layouts/settings/Layout.vue` now declares the `breadcrumbs` prop the
      pages were already sending; `SettingsLayoutTest` pins it.

- [x] The session list works on redis too (D-IDP-17, round 4 Task 25), which
      closes the `.env.example` / `config/session.php` mismatch above: a
      deployment copied from the example (`SESSION_DRIVER=redis`) now gets a
      real list instead of "no list on this installation".
      `Sessions\IndexedRedisSessionHandler` extends the
      `CacheBasedSessionHandler` that `SessionManager::createRedisDriver()`
      builds (Laravel 13 has no `RedisSessionHandler`) and keeps a per-user
      index beside the payloads — a meta hash per session id and a set per
      user, re-expired with `session.lifetime` on every write, so there is no
      gc and no job. It is registered with `Session::extend('redis', …)` in
      `IdentityServiceProvider::registerBindings()`, repeating the stock
      store wiring, so encryption, serialization and every env and chart
      value stay as they are. `Sessions\SessionRepository` (database, redis
      index, null) is what `SecurityController` and `SessionController`
      depend on, `SessionData::fromSummary()` replaced `fromModel()`, and
      `sessionsAvailable` is now the repository's own answer — on redis it is
      true only while the indexed handler really is in front of the store.
      `config/identity.php` carries `sessions.index_prefix` and
      `sessions.connection` (no env, no chart value); the index relies on
      `maxmemory-policy=noeviction`.
      Not backfilled: sessions established before the deploy carry no index
      entry and appear on the list from their next request onwards.

- [ ] Nothing scopes the redis index to a brand either — the same gap the
      `sessions` table has (see above). The meta hash has room for a brand id
      if a brand-scoped list ever turns out to matter; it would have to be
      written from `BrandContext` at `write()` time and the database half
      would still need its column.

- [ ] `Illuminate\Routing\Route::getController()` memoises the controller
      instance on the route object, which outlives a request under Octane and
      across two requests of one Pest test. Nothing is stale in production
      today (every binding a controller here injects is config-shaped only at
      construction and config does not move at runtime), but a test that
      flips `session.driver` between two requests silently keeps the first
      repository — `SessionManagementTest` now asserts each driver in a test
      of its own and says why. Worth a `.ai/rules/tests.md` entry, which is
      outside this module's files.

- [x] Passkeys as a sign-in method (bugfix round 2026-09-21, Task 16).
      `Features::passkeys()` over the vendored `laravel/passkeys`, with
      `config/fortify-options.php` carrying every feature's options — the
      inline `Features::twoFactorAuthentication([...])` form writes into a
      config key that a file of that name then replaces wholesale, so the
      options had to move out of `config/fortify.php` for `confirmPassword`
      to reach the passkey routes at all. Identity supplies the ULID
      `Models\Passkey` + migration + factory, `PasskeyData`, the "Passkeys"
      section of the Security page (`PasskeyList.vue`), "Sign in with a
      passkey" on the login page, a hand-written browser client
      (`resources/js/lib/webauthn.ts`, `webauthnCodec.ts` — no npm
      dependency), `ConsentAwarePasskeyLoginResponse` (the third login path
      through the contract-consent gate), the account-state check in
      `Passkeys::authorizeLoginUsing()`, a `PasskeyController::destroy()`
      that says 404 rather than 403 for another account's credential, and
      the `passkeys` rate limiter. The relying party is the **request
      host**, re-set per request by `BindPasskeyRelyingParty` on Fortify's
      seven passkey routes: one instance serves every brand domain and the
      console, and WebAuthn binds a credential to the host it was made on.
      Passkeys join the GDPR export and are deleted outright on
      anonymization, for the same reason a social identity is.

- [ ] `PasskeyTest` runs no real WebAuthn ceremony: the package ships no
      attestation/assertion test helper, so `StorePasskey` and
      `VerifyPasskey` are faked in the container and the posted bodies are
      credentials that deserialise but would never verify. The signature
      check, the challenge and origin comparison and the signature-counter
      update are covered only by the package's own suite. If a helper
      appears (or one is written against `Webauthn\\`'s test doubles), the
      store and login cases should run the ceremony end to end.

- [ ] Fortify registers `passkey.confirm-options` and `passkey.confirm` —
      confirming a password *with* a passkey — and nothing in the UI uses
      them yet: `ConfirmPassword.vue` still asks for the password, which is
      awkward for an account that has no password at all (a Steam-only
      account that added a passkey cannot add a second one). The two routes
      already carry `BindPasskeyRelyingParty` and the limiter, so this is a
      page change plus a `webauthn.ts` call.

- [ ] A passkey is per host by design (one relying party per brand domain),
      so a person with accounts on several of an operator's brand sites
      enrols one passkey per site. A cross-brand passkey would need every
      brand under one shared registrable domain and a `related origins`
      well-known document; it is out of scope until a customer asks.

- [x] Recovery codes are served once, enforced server-side (round 4, Task 26,
      D-IDP-18). `Http\Middleware\EnsureRecoveryCodesGrant` on Fortify's
      `GET two-factor.recovery-codes` — wrapped on in
      `IdentityServiceProvider::throttleUnhookedFortifyRoutes()`, the third
      reason that walk exists — plus `Listeners\MintRecoveryCodesGrant` on
      `TwoFactorAuthenticationConfirmed` and `RecoveryCodesGenerated`, the
      only two moments a genuinely fresh set exists (enabling writes the
      first set inline and dispatches neither). The grant is
      `session()->pull()`ed, so the first read consumes it; it names the
      account and is good for 60 seconds, the gap between the redirect and
      the page's own `fetch()`. Anything else answers 404 rather than 403,
      for the reason `PasskeyController::destroy()` says 404. No frontend
      logic changed: the page already fired exactly one GET per moment and
      none on reload.

      Rejected: replacing the route with our own controller (last
      registration wins in `RouteCollection`, so it would work) and
      `Fortify::ignoreRoutes()` with a hand-written set — both buy a copy of
      the vendor controller to maintain and enforce nothing a middleware
      does not. Rejected too: a one-time token in the URL (the redirect that
      carries it is the thing that gets replayed) and dropping the GET route
      for an Inertia prop on the confirmation redirect (the codes would then
      sit in the page's props and the history entry).

- [ ] The grant lives in the session, so the reveal is bound to the browser
      that confirmed. An operator resetting someone's second factor from the
      console mints nothing — correct today, because that path hands over no
      codes — but if administrative reset ever grows a "show them to the
      person" step it needs a grant of its own rather than a second reader of
      this key.

- [x] (#432, `Http\Middleware\EnsureAccountIsActive`, web group + priority slot before `auth`) Nothing checked `users.state` on a request that is already authenticated.
      A merge (#285) now destroys the closed account's sessions after the
      commit, but `LockUserAccount` and any other state change still leave a
      live session working until it idles out, because no web middleware logs
      out an authenticated user whose state is not Active. Add one guard
      (and the test: a locked or merged account's session request is a
      guest) rather than a session sweep per action. Left out of the 0.21.0
      merge fix round on purpose.
