# Operator console sign-in through OIDC — design

Date: 2026-10-19. Status: approved 2026-10-19 (scheduled for 0.30.0). Sub-project B of two; it reuses the "configuration default, UI override" resolver shape from A (`2026-10-19-social-sign-in-providers-design.md`) and ships after A. Target: **0.30.0** together with the other sub-project (decided 2026-10-19); the ADR-0015 steps move up one (Competition 0.31.0, Identity/Compliance/Platform 0.32.0). New Identity code is written in the ADR-0015 standard from the start (precedent #529 U1), so 0.32.0 converts only what exists today.0.0 programme.

## 1. Goal

Staff sign in to the operator console with the operator's identity provider (Authentik, Keycloak, Entra ID, … — any OpenID Connect provider). The first sign-in creates the account, and the IdP's groups decide the console roles. Defaults come from configuration (Helm values / env); the console overrides them.

Decisions in the conversation (2026-10-19): auto-create plus group → role mapping; password login stays next to OIDC with an "SSO only" switch and a break-glass; OIDC owns only the roles it granted.

## 2. What exists (develop 1bb9b71e)

- The console is the operator host (ADR-0029): ordinary Fortify auth on the `web` guard, the same `users` table, a separate session cookie (`<app>_operator_session`), passkeys bound per host, 2FA per account.
- Console access is a matter of roles: `ConsoleScope` classifies operator-scope and brand-scope role holders; admin routes need `EnsureOperatorHost`, `auth`, `ResolveConsoleScope`, `can:platform.access-admin`.
- No OIDC, SAML or SSO code. ADR-0054 rejected an unbranded operator login page for brand users and named OIDC as the shape for cross-brand sign-in; this design is for the console only.
- `social_identities` stores provider identities with unique `(provider, provider_user_id)`.

## 3. Protocol

- OpenID Connect authorization-code flow with **PKCE**, `state` and `nonce`; discovery from `<issuer>/.well-known/openid-configuration`; the ID token's signature is verified against the issuer's JWKS, and `iss`, `aud`, `exp`, `iat`, `nonce` are checked. Claims are read from the ID token, completed from the userinfo endpoint when the groups claim is absent there.
- The plan chooses the library (a Socialite-compatible generic OIDC driver or a small client on `web-token`/`firebase/php-jwt`); the requirements above are binding. Discovery and JWKS are cached (1 h), and a failed signature check refetches the JWKS once (key rotation).
- Routes only on the console host (`EnsureOperatorHost`): `GET /auth/oidc/redirect`, `GET /auth/oidc/callback` (throttled). One redirect URL to register at the IdP: `https://<admin host>/auth/oidc/callback`.

## 4. Sign-in flow

1. Callback validated (§3). The subject key is `iss|sub`.
2. **Find the account:** `social_identities` with provider `oidc` and that key → that user. Else, if the token says `email_verified = true`, a user with that address (case-insensitive) → link it (new `social_identities` row). An unverified e-mail never matches an existing account.
3. **Map roles** (§5). If no account was found and the mapping yields **no role**, refuse with "Für dein Konto ist kein Konsolenzugang eingerichtet." and create nothing.
4. **Create** when needed: name from `name` (else `preferred_username`), e-mail from `email`, `email_verified_at = now()` only if verified, no password, status Active, identity row linked.
5. Locked, anonymised and merged accounts are refused, as in social login.
6. **Sync roles** (§5), then log in on the console session (`remember` off), regenerate the session, record the login like Fortify does (brand-less, operator host).
7. If after the sync the user cannot reach the console (`platform.access-admin` false), log out and show the message from step 3.

Konventix 2FA and passkeys are **not** asked after an OIDC login: multi-factor is the IdP's job. The settings page says so. Logout ends the Konventix session only (RP-initiated logout is out of scope).

The `oidc` identity is never shown on brand "Linked accounts" pages and cannot be unlinked there; the console user page shows it read-only with "Verbindung lösen" for operators holding `identity.manage-console-sso`.

## 5. Group → role mapping

- **Groups claim**: configurable name (default `groups`), a list of strings (a single string is treated as a one-element list).
- **Mapping table** `console_oidc_role_mappings`: `id`, `group` string, `role_id` FK (spatie role), `brand_id` nullable FK. Operator-scope roles carry no brand; brand-scope roles require a brand (validated against the role's scope). Several rows per group allowed.
- **Grants table** `console_oidc_role_grants`: `user_id`, `role_id`, `brand_id` nullable — the roles this mechanism granted.
- **Sync on every OIDC login:** desired = mappings matched by the token's groups. Grant every desired role the user lacks and record it; revoke every recorded grant that is no longer desired and drop the record. Roles the user holds **without** a grant record (assigned by hand) are never touched, even if a mapping also names them — then the grant is not recorded and a later revocation will not remove the hand-assigned role.
- Revocation takes effect at the **next OIDC login**; running sessions keep their roles until then. The page states this. (Optional later: a scheduled re-check through the IdP; out of scope.)
- Each grant and revocation dispatches an auditable event (`ConsoleRoleGrantedByOidc`, `ConsoleRoleRevokedByOidc`), and account creation `UserCreatedByOidc`.

## 6. Settings

### 6.1 Values and resolution

| Field | Config / Helm | Notes |
| --- | --- | --- |
| enabled | `consoleOidc.enabled` → `CONSOLE_OIDC_ENABLED` | default false |
| issuer | `consoleOidc.issuer` | URL; discovery must succeed to enable |
| client id | `consoleOidc.clientId` | |
| client secret | secret group (`CONSOLE_OIDC_CLIENT_SECRET`) | encrypted in DB when set in the UI |
| scopes | `consoleOidc.scopes` | default `openid profile email groups` |
| button label | `consoleOidc.buttonLabel` | default "Single Sign-On" |
| groups claim | `consoleOidc.groupsClaim` | default `groups` |
| SSO only | `consoleOidc.enforce` | default false |
| break-glass | `consoleOidc.breakGlassEmails` | **config / Helm only, never the UI**; default: the install admin's address (`install.adminEmail`) |

Resolution as in A: a non-null UI value (operator row `console_oidc_settings`, Identity-owned, one row) wins over configuration. Resolver `Konventix\Identity\ConsoleSso\ConsoleOidcSettings` (scoped binding; `source(field)` for the UI; "whether, never what" for the secret). The mapping lives only in the database (no config default), so an empty mapping means no automatic access.

### 6.2 SSO only

When effective SSO-only is on and OIDC is enabled and its discovery currently resolves:

- Password login, passkey login, password reset and the "forgot password" link on the **console host** are refused, except for accounts whose e-mail is in the break-glass list.
- Brand hosts are not affected.
- `php artisan identity:console-sso:disable` clears the UI override of `enabled` and `enforce` (configuration defaults apply again) — the documented way out of a broken IdP when the break-glass account is unavailable.

If discovery fails while SSO-only is on, the login page shows the password form for break-glass accounts only and an error notice; it never silently opens password login for everyone.

### 6.3 Console page

**Einstellungen › Konsolen-Anmeldung** (`/admin/settings/console-sso`): connection fields with source labels, "Verbindung testen" (fetches discovery and JWKS, reports issuer, endpoints, key count — no sign-in), the callback URL, switches enabled / SSO only (with the break-glass list shown read-only and a warning when it is empty), the mapping editor (group, role, brand when the role is brand-scoped), and the notes from §4 (no Konventix 2FA) and §5 (revocation at next login).

The console login page shows "Mit <button label> anmelden" above the password form when enabled; with SSO only, the password form collapses behind "Notfallzugang".

## 7. Authorization and audit

- New capability `identity.manage-console-sso` (operator-only, Identity `Permission` enum, default granted to Operator Admin).
- Actions `SaveConsoleOidcSettings`, `SaveConsoleOidcRoleMappings`, `UnlinkConsoleOidcIdentity` — `AuthorizingAction`, ADR-0015 standard; the sign-in itself runs as the system actor `identity:console-oidc` for the account creation and role sync.
- Audit via `AuditRecorder` for settings (changed fields, secret as a flag) and mappings (added/removed rows), plus the events in §5.

## 8. Documents

- New ADR-0083 "Console single sign-on through OIDC" (scope: console only; auto-create only with a role; OIDC owns only its grants; break-glass from configuration; MFA delegated to the IdP; rejected: brand-host OIDC, SAML, SCIM provisioning).
- `app-modules/identity/SPEC.md` (Owns, Public contract, capabilities), operator guide chapter 06 (console sign-in), `docs/operations.md` (IdP client setup, Helm values, the CLI way out).

## 9. Tests

- A fake IdP in tests: discovery document, JWKS with a generated key, signed ID tokens; tampered signature, wrong `aud`, expired token, wrong `nonce` → refused.
- Matching: by `sub`; by verified e-mail (links); unverified e-mail does not match an existing account; locked/merged refused.
- Creation only with at least one mapped role; no account when the mapping yields nothing.
- Sync: grants added and recorded; removed when the group disappears; hand-assigned roles survive; brand-scoped mapping grants on the right brand.
- SSO only: password, passkey and reset refused on the console host; allowed for break-glass; brand hosts unaffected; discovery failure keeps password closed except break-glass; the CLI command clears the override.
- Routes 404 on brand hosts; settings page secret never in props; capability required; audit entries.

## 10. Out of scope

OIDC on brand hosts; SAML; SCIM or background de-provisioning; RP-initiated logout; several IdPs at once; mapping by claims other than one groups claim.
