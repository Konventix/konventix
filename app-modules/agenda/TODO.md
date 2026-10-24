# Agenda — TODO

> Living document. Update it in the same PR that changes the code: check off
> what you completed, add follow-ups you discovered. Do not generate status
> dashboards, percentages, or summary tables here.

The module was built in 0.9.0 (sub-project **C**, #106) to
`docs/superpowers/specs/2026-09-23-timetable-design.md`, in two halves: the
organizer's programme in 0.9.0 and the competition half in 0.9.1 (#331).

## Next

Nothing queued: both halves are built. The backlog below is somebody else's
module or a follow-up issue.

## Backlog

Left out of the competition half (#331), each waiting on something outside
Agenda:

- [x] **A renamed, re-slugged or moved competition** — `CompetitionDetailsChanged` (0.21.0, #332) updates the block and, on an event move, deletes the old programme's selection.
- [ ] **Following `CompetitionStarted` / `CompetitionFinished`** for a truer
      "Jetzt": a block now closes once Competition has projected an end
      (#364, below), but until then it still reads "now" the way an
      open-ended item does — two hours past the start — rather than
      reacting to the match state Competition already tracks.

Deferred by D-AGD-09 unless noted — each is somebody else's module, and none
is waiting on anything here:

- [ ] **Personal agendas / bookmarked items** — Community, when it exists. It
      is a per-participant list over Agenda's ids, not a second programme.
- [ ] **Capacity or sign-up per item** — Registration, on the day an item
      needs a seat limit. Agenda announces; it does not admit.
- [ ] **Speaker accounts** — today `speaker` is a plain value on the item and
      there is no GDPR handler because there is no personal data. Making a
      speaker a user reference means a `src/Gdpr/` exporter arrives with it.
- [ ] **Linking a location to a Resources zone** — `agenda_locations.venue_id`
      already names Event's venue; a zone is the finer seam, and it stays
      closed until Resources has something room-shaped to point at (D-AGD-07).

## Done

- [x] **The competition projection finds its row by the unique key** (0.35.4,
      #605, Round 16). `ProjectProgrammeCompetition` looked a block up by
      `brand_id` and `competition_id`, but `agenda_competitions` is unique on
      `competition_id` alone: a competition announced again under another
      brand id inserted a second row and the listener failed on the index. It
      now finds the row by `competition_id`, takes the payload's brand and
      facts, deletes an old programme's selection by `(event_id,
      competition_id)`, and meets a concurrent insert as a unique violation in
      a savepoint. Pest: same competition twice and re-announced under another
      brand, the lifecycle events under another brand, a repaired event move,
      and a rival insert between the read and the write.
- [x] **The board's Agenda coupling** (#364, competition board design §8.2,
      §8.3). A published item can carry a pause flag (`stop`/`slow`, both
      times required) that `Listeners\ProjectAgendaPause`, ungated on
      Competition's side, projects into a board pause; `agenda:announce-items`
      backfills it. Competition's `CompetitionEndProjected` closes an
      Agenda-selected competition's open-ended block:
      `agenda_competitions.ends_at`, projected by
      `ProjectProgrammeCompetition::handleEndProjected`, guarded against a
      projected end earlier than the block's own current start — the hazard
      a start move and its own re-announced end can cross in flight. Carried
      through `ProgrammeEntry`/`ProgrammeCellData` onto the public programme.
- [x] Write `SPEC.md` — purpose, ownership boundary, event contract.
- [x] **Task 1 — the model.** `agenda_tracks`, `agenda_locations`,
      `agenda_items` with the three time shapes and the check constraint that
      refuses an item with neither end; `Track`, `Location`, `AgendaItem`,
      `ItemState`; factories.
- [x] **Task 2 — the write path.** `AgendaItemData`, `TrackData`,
      `LocationData`; `SaveAgendaItem`, `SaveTracks`, `SaveLocations`,
      `PublishAgendaItem`, `CancelAgendaItem`; the three contract events; the
      `ManageAgenda` capability.
- [x] **Task 3 — the grid.** `ProgrammeBuilder` (rows are the distinct times
      that occur, half-open spans, untracked band, per-day split in the
      event's timezone) and `NowNext`.
- [x] **Task 4 — the three surfaces.** Public `/events/{slug}/programm`, the
      editor at `admin/events/{event}/agenda`, the hub card
      `agenda.now-next`, and the `agenda_event_summaries` projection they all
      read the event from.
- [x] **Task 5 — capabilities, activation, observability, docs.** The
      `agenda.programme-editor` default role; the
      `agenda_items_published_total` counter and its Platform-dashboard
      panel; `docs/operations.md` § *Programme*; this file and `SPEC.md`.
- [x] **The activation backfill.** `event:replay-details --with-state`
      (Event's command) re-emits each event's current lifecycle event, so a
      brand activating Agenda on events that predate the module gets a public
      programme instead of a 404. Every listener on Event's seven lifecycle
      events was checked for idempotency first; the list is in
      `docs/operations.md`, and a new listener on one of them owes the same
      check. The same run now re-emits `EventDaysChanged` too, unflagged
      (whole-branch review, I1): without it `agenda_event_summaries.days`
      stayed `NULL` and a backfilled event's programme rendered **empty**
      with a 200 however many items were published — the harder half of the
      gap to notice. Its two listeners were audited the same way, and
      Admission's `entrance_event_profiles.days` is filled by the same run.
- [x] **The competition half** (#331, D-AGD-01, design §4.5). Competition
      gained `CompetitionUnpublished`, a `slug` on `CompetitionPublished` and
      the backfill `competition:announce-competitions` (`CompetitionAnnounced`).
      Agenda gained `agenda_competitions`, projected ungated from those five
      events (design §8, amended), and `agenda_competition_entries`, the
      editor's selection behind `PUT admin/events/{event}/agenda/competitions`.
      `ProgrammeBuilder` and `NowNext` place a selected competition beside
      the items as an open-ended "Turnier" block at Competition's start,
      struck when cancelled, gone while unpublished, and back where the
      organizer put it when republished. No metric, on purpose (`SPEC.md`
      § *Observability*).
