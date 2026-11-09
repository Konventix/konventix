# ADR-0105: Badges by rule: an uploaded A6, a label on demand, rules per brand, event and ticket type

**Status:** accepted (2026-11-08, operator; decision log Round 33,
D-BDG-14 … D-BDG-31; GitLab #759). Amends ADR-0098 (points 1, 3 and the A6 being
made outside Konventix) and replaces D-ADM-05 (the console badge with a layout of
its own). It does not change ADR-0033: entrance devices stay free of personal
data. The planned number was 0102 and the planned round 32; both were taken by
the game server work (#760) before this was written.

## Context

ADR-0098 made the badge a pre-printed A6 plus a label printed at the first
check-in, with Konventix as the data source for the label and nothing else. In
use the operator needed more control than a switch per station: who gets a label
and who gets an A6 differs by brand, by event and by ticket type (crew,
sponsors, day tickets), the A6 has to reach visitors in different ways (a
download, the entrance printer, a prepared stack), and what the label shows is
the operator's call, not only the visitor's. The old console badge (D-ADM-05) had
a layout of its own that nobody maintained and put the entrance token in its QR,
against ADR-0098.

## Decision

1. **The A6 is an uploaded two-page PDF, the same for everybody and without
   personal data (D-BDG-14).** One per brand, one optional per event (the event's
   goes first). Konventix still designs nothing, but it keeps and hands out the
   file. It checks two A6 pages turned the same way and marks copies TESTSYSTEM
   off production (D-BDG-29, `setasign/fpdi`, already installed through the
   ZUGFeRD library and now required directly; dompdf stays for tickets).
2. **Routes (D-BDG-15):** download for holders and buyers, the entrance printer
   at the first check-in, batch print in the console. The rules say which apply.
3. **Rules (D-BDG-16, D-BDG-18):** label yes or no and the A6 with its routes,
   per brand, overridable per event, per ticket type and for crew; empty
   inherits. The brand's are the operator's alone (like LPPS); events and types
   need `admission.manage-badge-rules`. The rules are read at every use, so a
   change reaches sold tickets and waiting jobs (D-BDG-19).
4. **Label fields (D-BDG-20 to D-BDG-23):** per brand, overridable per event,
   each `always`, `choice` or `never`; the profile QR is a field of its own and
   still needs a username; crew shows its role always.
5. **The door (D-BDG-24):** the entrance feed carries one resolved table per event
   and the PWA shows what to hand over after the scan. Personal data stays out.
6. **Ledger (D-BDG-25):** medium and route; a reprint is an earlier entry of the
   same medium; the first download counts.
7. **Staff may always print (D-BDG-26):** from the console, with a notice and an
   audit entry where the rules say no.
8. **The old console badge goes (D-BDG-27).** The unread `badge_templates` table
   stays until a later release (no data is dropped with this one).
9. **Stations say what they print (D-BDG-28):** a job has a medium, a station
   reports `prints`. A client that never says (up to 1.2.0) prints labels only,
   so `api_version` stays 1.
10. **Without rules, as today for now (D-BDG-31).** D-BDG-17 ("without settings
    everything is off") is built as the config switch
    `admission.badges.without_rules` (`today` by default, `off` for D-BDG-17), so
    a deployment days before an event does not stop printing, and the operator
    flips it right after the production deploy. The A6 is off without a rule in
    both modes.

## Consequences

- With `off`, a brand that never saved rules gets no label and no A6; the Label
  stations tab and the brand card say so. Before the switch is flipped the brand
  must have saved its rules.
- The PWA can only show the ticket's own answer where it knows the ticket type.
  A scan carries ids only, so the door shows the crew answer for crew and, for
  others, the table's answer when every type agrees. Per-ticket types would need
  a new delta entry kind, which a cached bundle would store over a revoked row;
  that is a client-first change for a later release.
- A PDF with compressed cross-reference streams (some design tools write them)
  cannot be read by the free FPDI parser; the upload says so and asks for PDF 1.4.
- Staff prints against the rules are audited (`admission.a6-printed-against-rule`,
  `against_rule` on the label reprint entry), so overriding is visible.
