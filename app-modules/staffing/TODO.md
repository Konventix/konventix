# Staffing — TODO

> Living document. Update it in the same PR that changes the code: check off
> what you completed, add follow-ups you discovered. Do not generate status
> dashboards, percentages, or summary tables here.

## Next

- [ ] Complete and no-show on assignments (the last two states of the
      machine): nothing sets `completed` or `no_show` yet, and the crew
      section lists `accepted` only.
- [ ] The staffer-facing "my shifts" page and a public sign-up surface for
      self-service claims; today a helper claims through the console roster.

## Backlog

- [ ] Feature test proving every listener short-circuits when the `staffing`
      feature is off for the brand (ADR-0003) — the read-model projections
      and `ForgetCrewSectionCache` are ungated on purpose and are exempt.
- [ ] `AdmissionRevoked` → flag the person's open assignments for the lead
      (`SPEC.md`, "Consumes").

## Done

<!-- Move completed items here with the PR that finished them. -->

- [x] Shipped in slice 9, matching this list 1:1 (`ManageAssignments` =
      assign others).

- [x] Write `SPEC.md` — purpose, ownership boundary, event contract.
- [x] `TeamFactory` and `ShiftRoleFactory` no longer wrap a four-item
      `randomElement()` in `unique()`: it ran out after four rows and threw,
      which is fewer than one shift plan needs. Uniqueness now comes from the
      suffix, which is what it was always doing the work of. Found by the demo
      seed, which builds several shifts per event.
- [x] Migrations for `teams`, `shift_roles`, `shifts`, `assignments`, plus
      the read models `staffer_profiles`, `staffer_memberships` and
      `staffing_event_summaries`, projected from Identity's and Event's
      events and backfilled by `identity:replay-profiles` /
      `event:replay-details --with-state` (#130).
- [x] Assignment state machine as Actions — claim, assign, confirm,
      decline, release — with after-commit events and an audit trail (#130).
- [x] `AssignmentAccepted` → crew Admission, `AssignmentReleased` → badge
      revoked (Admission's listeners; slice 9 and #130).
- [x] Per-team approval opt-in (D-STF-01).
- [x] Shift coverage in one roster query (`RosterQuery` + `Roster\RosterAssembler`, #130; ADR-0015 #427).
- [x] Console roster: list and timeline views, teams page, shift editor,
      assign and confirm dialogs, nav entry, event-dashboard button (#130).
- [x] Public crew section on the event landing page, cached per event and
      busted by roster and profile events (#130).
- [x] `src/Gdpr/` export and anonymization (`StaffingGdprHandler`).
