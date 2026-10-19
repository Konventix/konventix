# Grundbegriffe

## Betreiber, Brand, Veranstaltung

Konventix ordnet alles in drei Ebenen:

- **Betreiber** — die juristische Person, die die Instanz betreibt (z. B. ein
  Verein). Pro Instanz gibt es genau einen Betreiber. Er hält die
  Rechtsangaben, die Konten der Personen und die Rechtstexte, die für alle
  Brands gelten.
- **Brand** — ein öffentlicher Auftritt mit eigenen Hostnamen, eigenem Design,
  eigenen Inhalten und eigener Modulauswahl, z. B. `sxlan.de`. Ein Betreiber
  kann beliebig viele Brands führen.
- **Veranstaltung** — ein konkretes Ereignis unter einer Brand, mit eigenen
  Anmeldearten, Ressourcen und Ablaufplan.

Konten gelten betreiberweit: Wer sich auf einer Brand registriert hat, meldet
sich mit demselben Konto auch auf jeder anderen Brand des Betreibers an.

## Admin-Konsole und Brand-Seiten

Konventix antwortet auf zwei Arten von Hostnamen:

| | Admin-Host | Brand-Hosts |
| --- | --- | --- |
| Beispiel | `admin.example.org` | `www.meine-lan.de` |
| Wer | Betreiber-Team, Brand-Teams | Teilnehmende, Besucher:innen |
| Was | **Admin-Konsole** unter `/admin` | öffentliche Seiten, Anmeldung, Shop |

Die Admin-Konsole gibt es nur auf dem Admin-Host, nie auf einer Brand. Welche
Brand gerade angezeigt wird, entscheidet dort die Brand-Auswahl der Konsole;
auf den Brand-Seiten entscheidet es der Hostname, unter dem die Seite
aufgerufen wird.

## Module

Jede Brand nutzt einen Grundbestand, der immer aktiv ist — Plattform,
Identität, Veranstaltungen, Anmeldung, Einlass, Verkauf, Nachrichten,
Compliance, Inhalte und Support. Weitere Module schaltest du pro Brand zu,
etwa Ablaufplan, Community, Turniere, Galerie, Ressourcen, Sponsoring oder
Helferplanung. Ein abgeschaltetes Modul ist für diese Brand vollständig
unsichtbar: keine Menüpunkte, keine Seiten, keine Mails.

## Zwei Arten von Team-Mitgliedern

- **Betreiber-Nutzer:innen** haben eine Rolle auf Betreiberebene (ab Werk:
  **Operator Admin**) und sehen in der Konsole alle Brands.
- **Brand-Nutzer:innen** haben nur Rollen auf einzelnen Brands und sehen in
  der Konsole nur diese Brands — und dort nur, was ihre Rollen erlauben.

Mehr dazu in [Rollen und Benutzer:innen](06-rollen-und-benutzer.md).
