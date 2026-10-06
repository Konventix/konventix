# ADR-0078: Rooms are answered by their subject's module

**Status:** accepted (2026-10-05; design
`docs/superpowers/specs/2026-10-05-release-0-21-0-design.md` A3). Amends
ADR-0067 ("sub-project B decides").

## Context

ADR-0067 made Community the owner of event-scoped rooms and left the access
rule for match and competition rooms to "sub-project B". Release 0.21.0 adds
both kinds (spec `docs/superpowers/specs/2026-10-05-release-0-21-0-design.md`
A3). Who may read a match room is a fact about rosters, entrant states and
match states — Competition's tables, which Community may not read (ADR-0004).

## Decision

- Platform owns `Konventix\Platform\Rooms\RoomSubjectType` and
  `RoomSubjectRegistry`. Each module registers the kinds it owns through
  `ModuleServiceProvider::registerRoomSubjects()`: Community registers
  `event`, Competition registers `competition` and `match`.
- Community keeps rooms, lines, moderation, push, presence, read markers,
  retention and GDPR, and asks the registry for `exists`, `describe`,
  `canRead`, `canWrite`, `canModerate` and `roleOf`. A kind nobody registered,
  or whose module is off for the brand, an unknown subject or a refused read
  is a 404 at every entry point (#324).
- `community.moderate-community` moderates every room on its brand
  (D-COM-04 kept); a subject type may add its own staff through
  `canModerate()`.
- Nothing is projected: a withdrawal or roster change applies on the next
  request, heartbeat or channel auth (D-CHT-03).

## Consequences

- Community imports no Competition class and Competition imports no
  Community class; both import Platform only.
- A new room kind is one enum case and one registered type.
