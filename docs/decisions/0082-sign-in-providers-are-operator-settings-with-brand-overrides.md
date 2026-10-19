# ADR-0082: Sign-in providers are operator settings with brand overrides

**Status:** accepted (2026-10-19; design
`docs/superpowers/specs/2026-10-19-social-sign-in-providers-design.md`,
#533). Amends decision log D-IDN-01 a second time (Discord returns; Google
stays dropped).

## Context

Steam has been the only social driver since D-IDN-01 was amended on
2026-08-19, and nothing could switch it: the Steam button was hard-coded on
the login page, Linked accounts listed every registered provider, and the
social routes answered on every host. Operators asked for Discord — for log-in
and for linking, which Competition's linked-account rule and GameOps need —
and for control in the console over what each brand offers, for Steam too:
logging in and linking separately, and creating an account separately from
logging in. Defaults have to come from the deployment, because a fresh
instance is configured before anyone can sign in.

## Decision

1. **Two providers behind `SocialProvider`.** Steam (OpenID 2.0, as before)
   and Discord (OAuth 2.0, `socialiteproviders/discord`, scopes
   `identify email`, Socialite's session-bound `state` as the CSRF defence).
   Discord's e-mail address only pre-fills the sign-up form; it is never
   trusted as verified and never links to an existing account.
2. **Three switches per provider: sign up, log in, link.** Sign up needs log
   in (an effective "sign up on, log in off" is off). With sign up off an
   unknown identity is turned away, pointing at linking where that is on;
   with log in off the button is gone and the callback refuses a known
   identity; with link off "Connect" is gone, linked identities stay and can
   be unlinked. The redirect 404s a switched-off action; the callback and the
   completion step re-check, because switches change while a person is at
   the provider.
3. **Resolution:** brand row ?? operator row ?? configuration
   (`identity.social.providers.<provider>.<action>`, env
   `SOCIAL_<PROVIDER>_<ACTION>`, chart `social.providers.*`), and false while
   the provider is unavailable. One table, `social_provider_settings`
   (operator row `brand_id = null`, brand rows override, null inherits),
   read once per request by the scoped `Social\SocialProviderSettings`. The
   console host resolves no brand, so the operator values apply there — no
   special case.
4. **Availability is credentials.** A provider is offered only while its
   required credentials resolve (Discord: client id and secret; Steam:
   none). Credentials are operator-only — one provider application per
   operator, never per brand — resolved console row (the client secret and the Web API key are stored
   encrypted; no credential is ever shown again) before
   environment (`DISCORD_CLIENT_ID`/`DISCORD_CLIENT_SECRET`,
   `STEAM_API_KEY`), and follow ADR-0058's "whether, never what": a page
   learns where a value comes from, never the value.
5. **Callbacks per host.** The callback is built on the host the person came
   from (brand-scoped sessions, ADR-0001), so every brand host and the
   console host are registered at Discord; the console lists them and warns
   above Discord's limit of ten.
6. **Authorization and audit.** `SaveSocialProviderSettings` and
   `SaveBrandSocialProviderOverrides` are ADR-0015 Actions with the
   operator-only capability `identity.manage-social-providers`; every save
   writes `identity.social-provider-settings.saved` with the provider, the
   scope, the switches that changed and whether a credential changed — never
   a value. Turning log-in off shows how many active accounts have no other
   way in and asks first.

### Alternatives considered

- **One central callback host with a cross-domain session hand-off.** One
  redirect URL at Discord instead of one per host, but the `state` and the
  login would land in the wrong host's session; carrying them over needs a
  signed hand-off token, a second redirect and a new attack surface, all to
  save a list the console prints. Rejected.
- **Credentials per brand.** Re-states the multi-seller assumption ADR-0058
  removed for Stripe and has the operator register the same application
  several times. Rejected; one Discord application per operator.
- **Configuration only.** What the chart does anyway, but the operator asked
  to switch providers without a redeploy. Kept as the default layer.
- **One switch per provider.** Cannot say "link Discord, but do not sign in
  with it", which is the GameOps and Competition case. Rejected.

## Consequences

- Login and Linked accounts render from `offered(brand)`; the sign-up
  completion page checks `allows(Signup)`; no page names a provider.
- Competition's `LinkedProvider` gains `discord`; a discipline that requires
  it works only on brands that offer linking Discord.
- Operators register one Discord application and every host's callback;
  adding a brand host means adding its callback there (the console shows the
  list).
- Removing Discord's credentials takes it offline everywhere at once; the
  switches keep their values for when the credentials return.
- The console OIDC settings follow the same shape — a configuration default
  that a console setting overrides — but are built separately and share no
  code with this resolver.
