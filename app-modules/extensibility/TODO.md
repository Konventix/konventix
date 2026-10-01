# Extensibility — TODO

> Living document. Update it in the same PR that changes the code: check off
> what you completed, add follow-ups you discovered. Do not generate status
> dashboards, percentages, or summary tables here.

## Next

- [ ] Slices 3–6 of the token API plan (0.15.0), per ADR-0073 and
      `docs/superpowers/specs/2026-09-30-token-api-design.md`.

## Backlog (post-release)

- [ ] Webhooks: signing, secret rotation, retries and backoff, dead-lettering,
      its own queue name.
- [ ] OAuth applications and scope mapping onto the modules' capability enums
      (ADR-0013), without duplicating them.
- [ ] Brand-scope tokens (a brand admin issuing a token for one brand).
- [ ] Confirm against ADR-0011 exactly what a proprietary plugin may touch, so
      the licensing line stays defensible.

## Done

- [x] Write `SPEC.md` — purpose, ownership boundary, event contract.
- [x] ADR-0073 and the token API design spec.
- [x] API host middleware, `ApiToken` principal, token console, error format.
