# Sign-in providers: Discord, and switches for sign-up, log-in and linking — design

Date: 2026-10-19. Status: approved 2026-10-19 (scheduled for 0.30.0). Sub-project A of two; B is `2026-10-19-console-oidc-design.md`, which reuses the settings resolver introduced here. Target: **0.30.0** together with the other sub-project (decided 2026-10-19); the ADR-0015 steps move up one (Competition 0.31.0, Identity/Compliance/Platform 0.32.0). New Identity code is written in the ADR-0015 standard from the start (precedent #529 U1), so 0.32.0 converts only what exists today.0.0 programme.

## 1. Goal

People can sign up, log in and connect their account with **Steam** and **Discord**. The operator decides per provider, with three independent switches — **sign up**, **log in**, **link** — which of these a brand offers. Defaults come from configuration (Helm values / env); the operator console overrides them for the whole operator, and each brand may override the operator.

What the user said (2026-10-19): Discord login and linking; configurable in the UI for Steam too; logging in and linking are separately switchable; defaults from configuration/values, overridable in the UI. Decisions in the conversation: operator default plus per-brand override; a third switch "sign up" separate from "log in".

## 2. What exists (develop 1bb9b71e)

- Steam via `socialiteproviders/steam` (OpenID 2.0) behind `Konventix\Identity\Social\SocialProvider`, registered in `SocialProviderRegistry` (`IdentityServiceProvider`), `SteamProvider` builds the callback per request host with a session nonce.
- Routes `auth/{provider}/redirect|callback` (throttled), `auth/{provider}/complete` (guest, signups open, consent), `settings/linked-accounts` (+ DELETE per provider).
- `SocialAuthController::callback`: signed in → `LinkSocialIdentity`; known identity → log in (locked/anonymised/merged refused); unknown → pending identity in the session → `CompleteSocialSignup` (name, e-mail, username, consent).
- `social_identities` (unique `(provider, provider_user_id)` and `(user_id, provider)`), operator-wide (ADR-0016). `UnlinkSocialIdentity` refuses to remove the last way in. `MergeUserAccounts` moves identities.
- No switch exists: the Steam button is hard-coded in `resources/js/pages/auth/Login.vue` and `LinkedAccounts.vue` lists every registered provider; social routes are reachable on the console host too.
- Capability `identity.manage-social-providers` exists (operator-only) and is unused.
- Credentials: `STEAM_API_KEY` only (`config/services.php`), delivered by the Helm secret group `social`.
- Decision log D-IDN-01 (amended 2026-08-19) says "Steam only; Discord dropped". **This design reverses that for Discord**; D-IDN-01 gets a second amendment.

## 3. Providers

| Provider | Protocol | Package | Credentials | Identity |
| --- | --- | --- | --- | --- |
| Steam | OpenID 2.0 (existing) | `socialiteproviders/steam` | Web API key (optional: nickname, avatar) | SteamID64 |
| Discord | OAuth 2.0 | `socialiteproviders/discord` | client id + client secret (required) | Discord user id (snowflake); nickname = `global_name` ?? `username`; avatar URL |

`DiscordProvider` implements `SocialProvider` like `SteamProvider`: it builds the redirect URL from the current request host, uses the OAuth `state` parameter (Socialite's stateful flow, session-bound) and requests the scopes `identify email`. It follows `.ai/rules/social.md`: `setRequest(request())` before every use, the redirect URL built per request with `route()`, never from `services.discord.redirect`, and the client id/secret set on the driver per request from the resolver (§5.3) — never cached in the singleton factory under Octane. The e-mail Discord returns only **pre-fills** the sign-up form; it is not marked verified — the normal verification mail follows, as for Steam.

A provider is **available** when its credentials resolve (Discord: id and secret; Steam: always). An unavailable provider behaves as if every switch were off, whatever the switches say, and the settings page says why.

## 4. The three switches

Per provider and per scope (operator, brand):

- **Sign up** — an unknown provider identity may create a new account (today's `complete` step). Also requires the operator's existing "sign-ups open" gate (`OperatorSettings::signupsOpen()`); that gate is unchanged and still wins.
- **Log in** — a known identity signs in; the button appears on the login page.
- **Link** — a signed-in person may connect the provider under "Linked accounts".

Rules:

1. Sign up requires log in: an effective "sign up on, log in off" is treated as sign up off; the UI disables the sign-up switch while log in is off.
2. Callback for an unknown identity with sign up off: no pending session; redirect to `login` with the message "Mit diesem <Provider>-Konto ist noch kein Konto verbunden. Melde dich an und verbinde es unter „Verknüpfte Konten“." — the second sentence only when link is on.
3. Link off: the "Connect" button is gone; identities that are already linked stay listed and can still be unlinked (the last-way-in rule of `UnlinkSocialIdentity` is unchanged). A link callback while link is off is refused with a flash.
4. Log in off: the button is gone and the callback refuses a known identity with "Die Anmeldung mit <Provider> ist derzeit nicht verfügbar. Melde dich mit E-Mail und Passwort an oder setze dein Passwort zurück." Accounts without a password can use "Passwort vergessen" — every account created through social sign-up has a real address (#293 placeholder accounts are covered by the address form).
5. The redirect route refuses (404) a provider whose requested action is off in the current scope; the callback re-checks, because switches can change between redirect and callback.

**Lock-out warning.** Before saving "log in off" for a provider at operator level, or as a brand override, the page shows the number of active accounts whose only way in is that provider (no password, no passkey, no other identity) and asks for confirmation. The count is operator-wide (accounts are operator-wide).

## 5. Where values come from

### 5.1 Resolution

```
switch(provider, action, brand?) =
    brand override (if brand and not null)
 ?? operator setting (if not null)
 ?? config('identity.social.providers.<provider>.<action>')
and available(provider)
```

Credentials: operator database value if non-empty, else `config('services.<provider>.*')` (env), else none.

On the **console host** there is no brand, so the operator values apply. Whether Steam (or Discord) log-in is offered on the console is therefore just the operator switch; no special case.

### 5.2 Storage

One table, Identity-owned:

`social_provider_settings` — `id` ulid, `brand_id` nullable FK (null = the operator row; one operator per instance), `provider` string, `signup` / `login` / `link` nullable booleans (null = inherit), `client_id` nullable string, `client_secret` nullable text (`encrypted`), `api_key` nullable text (`encrypted`), timestamps. Unique `(brand_id, provider)` (Postgres: `NULLS NOT DISTINCT`, or a partial unique index for the operator row). Credential columns are only ever written on the operator row; brand rows carry switches only.

### 5.3 Resolver

`Konventix\Identity\Social\SocialProviderSettings` (scoped binding, Octane-safe, the shape of `StripeCredentials`):

- `allows(string $provider, SocialAction $action, ?string $brandId = null): bool`
- `available(string $provider): bool`
- `credentials(string $provider): SocialCredentials` (internal; never in page props)
- `source(string $provider, string $field): 'database'|'environment'|'none'` and `switchSource(...)`: `'brand'|'operator'|'config'` — for the UI
- `offered(?string $brandId): list<ProviderOfferData>` — what the login and linked-accounts pages render

The rule "whether, never what": page props carry `hasClientSecret`, `clientIdSource`, never a secret.

### 5.4 Configuration and Helm

- `config/identity.php` → `social.providers.steam.{signup,login,link}` default `true,true,true` (today's behaviour); `discord.{signup,login,link}` default `false,false,false`. Env: `SOCIAL_STEAM_SIGNUP`, `SOCIAL_STEAM_LOGIN`, `SOCIAL_STEAM_LINK`, `SOCIAL_DISCORD_*`.
- `config/services.php` → `discord.client_id` (`DISCORD_CLIENT_ID`), `discord.client_secret` (`DISCORD_CLIENT_SECRET`), `redirect => null` (built per request).
- Chart: `social.providers.<p>.{signup,login,link}` in values (ConfigMap); `DISCORD_CLIENT_ID` / `DISCORD_CLIENT_SECRET` in the existing secret group `social` (`existingSecret` / `baoPath`). Writing the OpenBao entries is an operator step (Claude does not write to OpenBao).

## 6. Console UI

- **Einstellungen › Anmeldung** (`/admin/settings/sign-in`, operator host): one card per provider — availability with reason, credential fields (write-only; "gesetzt (Datenbank)" / "aus der Konfiguration" / "nicht gesetzt"; "Entfernen" falls back to the configuration), three tri-state switches "Standard (Konfiguration: an) / an / aus", the lock-out warning, and the **callback URLs** to register at the provider: `https://<host>/auth/discord/callback` for every brand host (primary and aliases) and the console host. Discord accepts up to ten redirect URLs; the page warns above ten.
- **Brand edit page**: card "Anmeldung mit Steam und Discord" — per provider three tri-states "wie Betreiber (an) / an / aus".
- **Login page** (`auth/Login.vue`) and **Linked accounts** render from `offered(brand)`; no hard-coded provider.
- Strings in `app-modules/identity/lang/de.json` (du-form).

## 7. Authorization and audit

- Action `SaveSocialProviderSettings` (operator row: switches + credentials) and `SaveBrandSocialProviderOverrides` (brand rows), both `AuthorizingAction`, capability `identity.manage-social-providers` (operator-only, already declared). Identity is converted by 0.31.0; these Actions are written in the ADR-0015 standard from the start.
- Every save writes an audit entry via `AuditRecorder` (`identity.social-provider-settings.saved`): provider, scope, changed switches (old → new), "client secret changed" as a flag, never a value.

## 8. Effects elsewhere

- Competition: the discipline rule `requires_linked_provider = discord` becomes satisfiable; the linked-identity projection already listens to `SocialIdentityLinked/Unlinked`.
- GDPR: `social_identities` export already covers new providers; the settings table holds no personal data.
- `MergeUserAccounts` unchanged (moves identities, refuses two of the same provider).

## 9. Documents

- New ADR-0082 "Sign-in providers are operator settings with brand overrides" (resolution order, availability, three switches, per-host callbacks, rejected: central callback host with a cross-domain session hand-off).
- `docs/inventory/decision-log.md` D-IDN-01: second amendment (Discord back, Google still dropped).
- `app-modules/identity/SPEC.md`: Social login section, capability now used, open question closed.
- Operator guide `docs/guide/{de,en}/06` or `03`: the sign-in settings page.
- `docs/operations.md`: Discord application setup (redirect URLs), the OpenBao keys.

## 10. Tests

- Resolver matrix: config only; operator overrides config; brand overrides operator; null inherits; unavailable Discord forces off; sign up without log in is off.
- Flows per switch, for Steam and Discord (Socialite mocked): sign up on/off (incl. signups closed), log in on/off, link on/off, unknown identity messages, switch changed between redirect and callback.
- Console host uses the operator values.
- Login and linked-accounts props list exactly the offered providers.
- Lock-out count (password-less, single-identity, active accounts only).
- Settings page: secrets never in props; "Entfernen" falls back to env; audit entries without values; capability required (403 for a brand admin).
- vitest for the tri-state switch component and the provider cards.

## 11. Out of scope

Google or further providers; per-brand credentials (one Discord application per operator); using Discord e-mail as verified; Discord guild/role checks; avatar sync after linking.
