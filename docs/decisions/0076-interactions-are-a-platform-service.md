# ADR-0076: Interactions are a platform service

**Status:** accepted (2026-10-02; design
`docs/superpowers/specs/2026-10-02-gallery-and-interactions-design.md`,
plan `docs/superpowers/plans/2026-10-02-0-19-0-gallery-and-interactions.md`,
#408, #409) — builds on ADR-0004 (modules do not import each other) and
ADR-0065 (members are shown by handle only).

## Context

Comments, likes and reports exist three times, each a little different:
Content has news comments with states and a counter-only report (a number on
the comment, no reporter, no reason), Community has profile walls with
comments and likes but no reports, and the shoutbox has its own report table.
Galleries (#410) would have been the fourth copy. ROADMAP slice 26 already
asked for one shared table.

Every copy re-decided who may see a comment, who may delete it, how a report
is resolved and how the counters stay right, and every copy got one of those
slightly wrong. Moderators had one queue per module.

## Decision

**Platform owns comments, reactions and reports for every module. A module
describes what can be interacted with; Platform enforces the rules.**

1. **D-INT-01 One service, one subject triple.** Interactions are keyed by
   `(module, subject_type, subject_id)` in four Platform tables:
   `interaction_comments`, `interaction_reactions`, `interaction_reports`
   and `interaction_subject_counters`. Modules never build comment, like or
   report tables again.
2. **D-INT-02 Modules describe subjects, Platform asks.** A module
   registers a `SubjectType` per kind of thing at boot; Platform imports no
   module. The contract:

   ```php
   interface SubjectType
   {
       public function module(): string;
       public function type(): string;
       public function exists(string $id): bool;
       public function canView(?Authenticatable $user, string $id): bool;
       public function canInteract(Authenticatable $user, string $id): bool;
       public function commentMode(string $id): CommentMode;
       public function describe(string $id): SubjectDescription;
       public function removeSubject(string $id, string $reason, string $moderatorUserId): void;
   }
   ```

   `removeSubject()` receives the moderator so the module can write its own
   audit trail; a type whose `describe()->removable` is false throws
   `LogicException`. Two optional interfaces narrow a type:
   `LimitsInteractions::allows(InteractionKind)` for a subject that only
   takes some kinds (a shoutbox message is reported, never liked or
   commented), and `HasSubjectOwner::ownerId()` so the owner of a subject
   (a profile's wall owner) may delete comments on it. `describe()` and
   `removeSubject()` also run on the operator console with no ambient
   brand, so they escape `BrandScope` themselves.
3. **D-INT-03 Comments.** One reply level (a reply to a reply attaches to
   the thread root); states `visible`, `pending`, `hidden`, `removed`; body
   at most 2000 characters, plain text with links rendered safely.
4. **D-INT-04 Reactions are likes.** One per person and subject, on
   subjects and on comments. Counts are recomputed from the rows, never
   incremented, so a replayed, double-clicked or racing request converges on
   the truth; the write is an `insertOrIgnore`, a second identical write is
   a normal answer, not a unique-index error.
5. **D-INT-05 Comment mode per subject.** `off`, `open` (visible at once),
   `premoderated` (visible after approval). The subject type answers it.
6. **D-INT-06 Reports.** On any subject or comment, with a reason (`spam`,
   `abuse`, `personal_rights`, `illegal`, `other`) and an optional note. A
   reporter's second report on the same target is refused permanently, also
   after the first was resolved. Resolving a target closes all of its open
   reports as `upheld` or `dismissed` with a resolution (`hidden`,
   `removed`, `subject_removed`, `none`). `ResolveReport` runs in a fixed
   order: close the reports, recount, dispatch `ReportResolved`, and only
   then `SubjectType::removeSubject()`. The subject removal is last because
   it may purge the interactions themselves (`SubjectPurger`), so there is
   nothing left to recount after it.
7. **D-INT-07 One moderation queue** in the operator console for all
   modules: reported targets and pending comments. It replaces Content's
   comment moderation page and the shoutbox report list (#409); shoutbox
   room tools stay on the shoutbox page.
8. **D-INT-08 One permission,** `platform.moderate-interactions`, replaces
   `content.moderate-comments` and the report part of
   `community.moderate-community`. It arrives with the queue in #409, with a
   migration granting it to every role that held either.
9. **D-INT-09 Migration, not a reset.** Existing profile comments and
   likes, news comments, likes and reports and shoutbox reports move into
   the new tables, then the old tables are dropped. A part whose migration
   is disproportionate may be discarded (no production instance exists yet)
   and is named in the release notes: Content's counter-only reports have
   no reporter and no reason and are discarded.

Rules that follow from these and hold for every subject type:

- **Unknown or inactive subject types answer 404.** So does any refusal a
  viewer could otherwise observe (a subject they may not see, another
  brand's id): the endpoints never answer 403 and never leak existence.
- **Counters are recounted, never incremented** (D-INT-04), per subject and
  per comment.
- **`event_id` is stamped from `describe()`** at write time, so the
  moderation queue can filter by event without asking modules.
- **Account deletion keeps text.** A deleted member's comments stay with a
  null author and render as "deleted account"; their reactions and reports
  are deleted and the counts recomputed. Platform's GDPR part exports a
  member's own comments, reactions and reports.
- **Authors are shown by handle only** (ADR-0065), never by name.
- **Throttling per user:** `interactions-comment` 10/min,
  `interactions-react` 60/min, `interactions-report` 10/hour.

### EventAudience (D-AUD-01)

Visibility "event users" (galleries, and any later subject) is a Platform
contract, `Platform\Audience\EventAudience::includes(userId, eventId)` with
`eventIdsFor(userId, brandId)` for list filtering. Modules contribute through
tagged `EventAudienceContributor` bindings; with none bound it answers false
(fail closed), and the answer is memoised per request. The contributors:

- **Registration** — the member has a valid registration;
- **Admission** — the member holds a ticket or an admission for the event;
- **Staffing** — the member has an accepted or completed shift assignment
  at the event (the design said "accepted"; completed assignments stay
  because a shift that is over does not make the person a stranger).

There is no second participation read model: each module answers from its
own tables.

## Consequences

- Modules never build comment, like or report tables again. A new
  interaction needs a subject type, not a table.
- `tests/Unit/ArchitectureTest.php` guards the boundary: Platform's
  interaction and audience code imports nothing from another module except
  Compliance's audit contract (ADR-0004's one sanctioned door).
- #409 moves every existing use onto the service and drops the old tables;
  what cannot move (Content's counter-only reports) is discarded and named
  in the release notes.
- One moderation queue and one permission replace three of each; operators
  moderate in one place.
- Platform's pages and endpoints are the only place the rules live, so a fix
  to throttling, counters or report resolution lands once.
- Subject types carry the cost of answering `canView`/`canInteract` quickly:
  Platform calls them for every interaction request.
