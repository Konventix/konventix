# Konventix guide · Konventix-Handbuch

Getting-started documentation for the people who run Konventix, as opposed to
the people who develop it (see `docs/architecture/` and `docs/decisions/` for that).

Einstiegsdokumentation für alle, die Konventix betreiben und verwalten — nicht
für die Entwicklung (dafür `docs/architecture/` und `docs/decisions/`).

| | Deutsch | English |
| --- | --- | --- |
| Start | [de/README.md](de/README.md) | [en/README.md](en/README.md) |

**Scope of this first edition:** operators and admins, from a fresh install to
a brand that is ready for its first event. Guides for event organizers
(events, tickets, admission) follow.

## Writing for this guide

- German and English pages mirror each other one to one, same file numbers.
  A change to one language lands in the same MR as the other.
- Quote UI labels exactly as the screen shows them — German labels from
  `lang/de.json` and `app-modules/*/lang/de.json`, English labels are the
  translation keys. Bold for buttons and fields, the menu path as
  **Group › Entry**.
- The German pages address the reader with "du", like the application does.
- Describe what the person does and sees, not how the code works. Link an ADR
  only where it answers "why is it like this?".
