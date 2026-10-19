# ADR-0083: Console single sign-on through OIDC

**Status:** accepted (2026-10-19; design
`docs/superpowers/specs/2026-10-19-console-oidc-design.md`, #534, 0.30.0).
Builds on ADR-0029 (the console is the operator's host) and uses the
"configuration default, console override" shape of ADR-0058 and ADR-0082.

## Context

The operator console logs staff in with Fortify: a password, optionally a
passkey and a second factor per account, and roles assigned by hand on the
roles page. Operators who already run an identity provider (Authentik,
Keycloak, Entra ID) keep their staff, their groups and their MFA there and
want the console to follow it. ADR-0054 rejected an unbranded operator login
page for brand users and named OIDC as the shape for a later cross-brand
sign-in; that question stays open. This decision is about the console only.

## Decision

1. **Console only, one provider.** OpenID Connect authorization-code flow
   with PKCE (S256), `state` and `nonce`, on the operator host only:
   `GET /auth/oidc/redirect` and `GET /auth/oidc/callback`; a brand host
   answers 404. One redirect URL is registered at the provider. The issuer
   and every endpoint it names must be https (http only with
   `APP_ENV=local`).
2. **Verified tokens.** Discovery and JWKS come from the issuer and are
   cached for an hour (the key set only once it parses); a failed signature
   refetches the key set once, bounded across requests (key rotation). The
   ID token's signature and `iss`, `aud` (with `azp` for several audiences),
   `exp`, `iat`, `nonce` are checked; HMAC tokens are refused. When the ID
   token lacks the groups claim, userinfo for the same subject completes it.
3. **Accounts.** The subject `iss|sub` is a `social_identities` row with the
   provider `oidc`. An account is found by it, else linked by a *verified*
   e-mail address, else created, and only when the provider's groups map to
   at least one console role. An unverified address at the provider never
   matches, and an address match links only a local account whose own
   address is confirmed (`email_verified_at`); an unconfirmed local account
   with that address is refused as an address conflict. Locked, anonymised
   and merged accounts are refused.
4. **Roles.** A group -> role mapping (several rows per group; the brand comes
   with a brand-scoped role) decides. Every OIDC sign-in grants missing
   mapped roles and revokes the ones it granted before and no longer maps.
   OIDC owns only its grants (`console_oidc_role_grants`); a role assigned
   by hand is never touched. A merge moves the closed account's grant
   records to the survivor (a grant the survivor already has collapses into
   its own; a role it holds by hand stays hand-assigned and its record is
   dropped), so ownership survives the merge. Revocation takes effect at
   the person's next OIDC sign-in. If the synced roles do not open the console, the person is
   signed out again.
5. **Configuration defaults, console overrides.** Helm values
   `consoleOidc.*` and the secret `CONSOLE_OIDC_CLIENT_SECRET` (secret group
   `social`) are the defaults; the console page's non-null values win. The
   client secret is the only encrypted field of the settings row. The
   mapping lives only in the database.
6. **SSO only and break-glass.** SSO only is in force when sign-in is on,
   "SSO only" is set and the connection is configured (issuer, client id and
   secret resolve); a half-configured install keeps the password open and
   the page warns. In force, the console host refuses password, passkey,
   password reset and social sign-in for everyone whose address is not on
   the break-glass list, which comes from configuration only (default: the
   install admin's address). A discovery failure never opens password login:
   only the break-glass addresses keep the password form. `php artisan
   identity:console-sso:disable` clears the console's switches.
7. **MFA belongs to the provider.** No Konventix second factor or passkey
   step follows an OIDC sign-in; the session is never remembered.
8. **Authorization and audit.** The capability `identity.manage-console-sso`
   is operator-only and works only together with the platform's
   role-management capability (`platform.manage-roles`): saving the group
   mapping *and* saving the connection need both. Whoever controls the
   issuer controls which identity a sign-in resolves to, so issuer control
   is account control and is gated like assigning a role by hand; without
   role management the page shows the connection read-only.
   The sign-in runs as the system actor `identity:console-oidc`; account
   creation, linking, unlinking, grants and revocations are auditable
   events, settings and mapping changes and the CLI reset are recorded
   through `AuditRecorder` (the secret as a flag, never a value). "Test
   connection" answers every failure uniformly, so it is no probe of the
   network behind the issuer.

9. **No password reset for unvouched accounts.** An account created by OIDC
   whose address the provider did not vouch for (an `oidc` identity and
   `email_verified_at` null) gets no reset link: the request answers the
   usual generic response inside the broker's timebox and writes no token,
   and a reset submission is refused. The person signs in through the
   identity provider; once the address is confirmed through the normal
   verification flow, a reset works as for anyone.
10. **Own rate-limit bucket.** `/auth/oidc/*` throttles at 30 a minute under
    its own key prefix (`console-oidc`), so staff behind one address do not
    share a bucket with brand-host social sign-ins.

## Alternatives rejected

- **OIDC on brand hosts.** A brand's login stays branded and per host
  (ADR-0054); cross-brand sign-in is its own decision.
- **SAML.** The providers operators use speak OIDC; SAML would add a second
  protocol stack for no one asking.
- **SCIM or background de-provisioning.** Revocation at the next sign-in is
  enough for a console whose sessions are short; a scheduled re-check can
  follow later.
- **Several providers at once**, and mapping by claims other than one
  groups claim.
- **A Socialite OIDC driver.** The flow is small, `firebase/php-jwt` is
  already present, and the checks above are easier to read and test in one
  place than through a driver's extension points.

## Consequences

- A working provider is now on the console's critical path; the break-glass
  list and the CLI are the documented way back (`docs/operations.md`).
  A break-glass reset mail is not sent for an account without brand
  membership on a multi-brand instance; the CLI is the way out there.
- Staff accounts created by OIDC have no password; they reach brand sites
  only through "Passwort vergessen" or another way in.
- Identity owns three new tables and eight new audit actions (five
  `identity.console-oidc.*`, three `identity.console-sso.*`); no other
  module sees the `oidc` identity.
