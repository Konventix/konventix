# Sponsoring — TODO

> Living document. Update it in the same PR that changes the code: check off
> what you completed, add follow-ups you discovered. Do not generate status
> dashboards, percentages, or summary tables here.

## Next

- [ ] Tiers and display weights, and placement rules per tier (#46).

## Backlog

- [ ] A prize saved while its sponsor is being deleted is not locked against the delete (Competition's rows are out of reach); it may keep a dangling id that renders as a prize without its sponsor.

- [ ] Count an event as ended when it is concluded by hand, not only at its
      scheduled end (open question, see `SPEC.md`: such an event counts as running until
      then; needs a lifecycle state in `sponsoring_event_summaries`
      and `event:replay-details --with-state`).
- [ ] Rotation or randomised order on the hub card and in the Sponsors block.
- [ ] Click statistics for sponsor links.
- [ ] SVG logos — blocked on the media library accepting a sanitised SVG.
- [ ] Multilingual sponsor descriptions (ADR-0068 content locales).
- [ ] Sponsor tickets (#113) and sponsor self-service accounts.
- [ ] A client-side Markdown preview in the sponsor form (today: the saved
      text, rendered by the server) — needs a dependency decision.

- [ ] Batch the logo URL lookups: `PublicSponsors::of` does one primary-key
      lookup per logo (light and dark) for each sponsor shown. Fine at
      today's list sizes; batch when a surface shows many sponsors.
- [ ] The `event.landing.after` closure has no failure guard; a throwing
      sponsor query breaks the event page. Same as the other modules'
      landing slot closures, so fix them together in Platform's slot
      registry, not here.

## Done

- [x] Competition sponsors (0.23.4, `docs/superpowers/plans/2026-10-11-competition-sponsors-and-prizes.md`): read model, selection, console page and editor link, `SponsorDisplay`, delete guard for selections and prizes.
- [x] Write `SPEC.md` — purpose, ownership boundary, event contract.
- [x] Event sponsors (0.14.0, `docs/superpowers/plans/2026-09-30-event-sponsors.md`):
      sponsors with landscape light/dark logos from the media library,
      Event › Sponsors with manual order, the D-SPO-04 visibility rule, the
      live hub card, the event page section, the "Sponsors" and
      "Sponsor Hero" blocks, the delete guard over events and page blocks,
      default roles Sponsor Manager and Event Sponsors, the event read model
      backfilled by `event:replay-details`.
