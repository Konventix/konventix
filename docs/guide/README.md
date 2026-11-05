# Konventix guide · Konventix-Handbuch

Getting-started documentation for the people who run Konventix, as opposed to
the people who develop it (see `docs/architecture/` and `docs/decisions/` for that).

Einstiegsdokumentation für alle, die Konventix betreiben und verwalten — nicht
für die Entwicklung (dafür `docs/architecture/` und `docs/decisions/`).

| | Deutsch | English |
| --- | --- | --- |
| Start | [de/README.md](de/README.md) | [en/README.md](en/README.md) |
| Module introductions | [de/modules/README.md](de/modules/README.md) | [en/modules/README.md](en/modules/README.md) |
| Demo brand and test instance | [de/08-demo-brand-und-testumgebung.md](de/08-demo-brand-und-testumgebung.md) | [en/08-demo-brand-and-test-instance.md](en/08-demo-brand-and-test-instance.md) |
| Badges at the entrance | [de/10-badges-am-einlass.md](de/10-badges-am-einlass.md) | [en/10-badges-at-the-entrance.md](en/10-badges-at-the-entrance.md) |
| Connecting Konventix to Claude | [de/11-konventix-mit-claude-verbinden.md](de/11-konventix-mit-claude-verbinden.md) | [en/11-connecting-konventix-to-claude.md](en/11-connecting-konventix-to-claude.md) |

**Scope of this edition:** for operators and admins, the path from a fresh
install to a brand that is ready for its first event (pages 1 to 7). For event
organizers, a short introduction to each of the 21 modules (what it is for,
who works with it, where to find it, everyday tasks), and a page on the demo
brand on the test instance (page 8), where organizers practise with seeded data
before their next event.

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
