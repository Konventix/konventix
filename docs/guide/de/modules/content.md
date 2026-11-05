# News und Ankündigungen (content)

Hier schreibt die Brand ihre Neuigkeiten: News für alle und Ankündigungen, die
Menschen auch aktiv erreichen (in der App und per Mail). Ein Eintrag beginnt als
Entwurf, wird sofort veröffentlicht oder für später geplant und lässt sich
zurücknehmen oder archivieren.

**Immer aktiv** (Kernmodul, kein Modul-Schalter).

## Wer damit arbeitet

- **Content Editor** schreibt und bearbeitet Einträge, veröffentlicht aber nicht.
  **Brand Admin** darf zusätzlich veröffentlichen, planen, zurücknehmen und
  archivieren, ebenso jede Rolle, der der Betreiber dieses Recht gibt.
- **Moderator** prüft Kommentare. Gäste und Teilnehmende lesen; kommentieren geht
  nur mit einem Konto.

Rollen vergibt der Betreiber, siehe
[Rollen und Benutzer:innen](../06-rollen-und-benutzer.md).

## Wo du es findest

- Konsole: **Inhalte › Inhalte** (`/admin/content`). Die Gruppe **Inhalte** enthält auch Seiten, Menü und Fußzeile der
[Plattform](platform.md); die Medien liegen unter **Plattform › Medien**.
- Auf der Brand: der Menüpunkt **News** (`/news`), ein Beitrag unter
  `/news/<Slug>`; für eigene Seiten gibt es den Block **Neueste News**.
- Dringende Ankündigungen erscheinen als Banner auf jeder Seite (mit
  **Ankündigung ausblenden**), die aktuellen im Live-Hub (`/live`) in der Karte
  **Ankündigungen**.

## Wichtige Begriffe

- **Typ** — **News**, **Ankündigung** oder **Seite**. Die News-Liste zeigt keine
  Einträge vom Typ Seite.
- **Status** — **Entwurf**, **Veröffentlichung geplant**, **Veröffentlicht**,
  **Nicht mehr veröffentlicht**, **Archiviert**.
- **Sichtbarkeit** — **Alle** oder **Eingeloggte Nutzer:innen**. Wer nicht lesen
  darf, bekommt eine „nicht gefunden“-Seite.
- **Dringlichkeit** (Ankündigungen) — **Normal** oder **Dringend**. Dringend zeigt
  das Banner und umgeht Sammelzeiträume und Ruhezeiten der Nachrichten.
- **Benachrichtigen** (Ankündigungen) — wen die Mitteilung erreicht: **Alle
  Mitglieder der Brand**, **Bestätigte Angemeldete der Veranstaltung** oder
  **Ticketinhaber:innen der Veranstaltung**; unabhängig davon, wer die Seite lesen
  darf. Die beiden letzten brauchen eine **Veranstaltungs-ID**; du findest sie in
  der Adresse der Veranstaltung in der Konsole (`/admin/events/<ID>`).

## Typische Aufgaben

**Eine News veröffentlichen**

1. Wähle **Inhalte › Inhalte › Neuer Eintrag**: **Brand**, **Typ**, **Titel**,
   **Slug** (folgt dem Titel), **Anlegen**. Der Eintrag ist ein Entwurf.
2. Schreibe **Vorschautext** und **Text** (reiner Text, Zeilenumbrüche bleiben,
   keine Formatierung), setze bei Bedarf **Kommentare erlauben**, **Speichern**.
3. Klicke in der Karte **Veröffentlichung** auf **Veröffentlichen**. Für später
   trägst du erst bei **Veröffentlichen am (leer lassen für sofort)** einen
   Zeitpunkt ein; der Knopf heißt dann **Veröffentlichung planen**. Binnen einer
   Minute nach dem Zeitpunkt ist der Beitrag live.

**Eine Ankündigung verschicken**

1. Lege einen Eintrag vom Typ **Ankündigung** an und setze **Dringlichkeit** und
   **Benachrichtigen**. Mit **Den ganzen Text per Mail senden** steht der Text in
   der Mail, sonst nur Titel und Link.
2. Speichere und schicke in der Karte **E-Mail** eine Probe: Adressen in das Feld
   **Testempfänger:innen (eine Adresse pro Zeile, höchstens 10)**, dann **Test
   senden**. Ein Test veröffentlicht nichts.
3. **Veröffentlichen**. Bleibt **Benachrichtigen (in der App und per Mail)**
   abgehakt, geht die Mitteilung raus; ohne Haken veröffentlichst du still. Die
   Karte **E-Mail** zählt den Versand (**Gesendet**, **Eingereiht**,
   **Zurückgehalten** …).

**Zurücknehmen** — **Veröffentlichung zurücknehmen** nimmt den Eintrag von der
Seite, **Archivieren** endgültig.

## Gut zu wissen

- Ein **Content Editor** sieht die Knöpfe zum Veröffentlichen, wird aber
  abgewiesen.
- Ändert ein veröffentlichter Eintrag seinen **Slug**, funktionieren bestehende
  Links nicht mehr.
- Ein geplanter Eintrag, den du zurücknimmst, geht nicht von selbst live; ein
  archivierter kommt nicht zurück.
- Bei vielen Empfänger:innen verteilt das Mail-Kontingent den Versand über
  Stunden; die Karte **E-Mail** nennt, wann er voraussichtlich fertig ist. Siehe
  [Nachrichten](messaging.md).
- Kommentare schaltest du pro Eintrag ein; geprüft werden sie unter
  **Plattform › Moderation** (Knopf **Moderationswarteschlange** am Eintrag).
- Feste Seiten wie das Impressum gehören nach **Inhalte › Seiten**.

## Per Skript oder mit Claude schreiben

Die Token-API (`/v1`) und die Claude-Verbindung können Einträge auflisten, lesen, anlegen, ändern, veröffentlichen, zurücknehmen und archivieren, mit denselben Content-Rollen wie die Konsole: `content.view-entries` zum Lesen, `content.manage-entries` zum Anlegen und Ändern, `content.publish-entries` zum Veröffentlichen, Zurücknehmen und Archivieren. Löschen, Test-Mails und Kommentare gibt es dort nicht.

- **Veröffentlichen verschickt keine Mail, solange der Aufruf nicht `notify: true` setzt.** Das ist das Gegenteil der Konsole, wo der Haken **Benachrichtigen** gesetzt ist. Mit `notify: true` schreibt eine Ankündigung ihrer ganzen Benachrichtigungs-Zielgruppe (Mitglieder, Registrierte oder Zugelassene) einmal, als Hinweis in der App und als Mail; zurückholen lässt sich das nicht. Eine geplante Veröffentlichung behält die Wahl und verschickt beim Livegang Mail oder eben nicht; der Eintrag zeigt sie als `notifyOnPublish`.
- Ein neuer Eintrag ist immer ein Entwurf. Ein Token ist keine Person, ein damit angelegter Eintrag hat daher keine Autor:in; über Claude bist du die Autor:in.
- Jeder Schreibzugriff steht im Audit-Log, mit dem Token oder dir als Akteur, samt der Angabe, ob Mail gewünscht war. Mit `dryRun` wird ein Aufruf probiert und zurückgerollt: nichts wird gespeichert, niemand angeschrieben und kein Audit-Eintrag geschrieben.

## Auf der Demo-Brand ausprobieren

- Öffne bei **Demo-LAN Vorverkauf** die **News**: „Vorverkauf gestartet“ ist
  veröffentlicht, mit einem Kommentarverlauf samt Antwort der Redaktion, einem
  entfernten Spam-Kommentar und einem gemeldeten, der unter **Plattform ›
  Moderation** wartet. Dazu kommen ein Beitrag, der mit dem Status
  **Veröffentlichung geplant** in der Konsole wartet, einer nur für
  **Eingeloggte Nutzer:innen** und einer, der veröffentlicht und wieder
  zurückgenommen wurde (**Nicht mehr veröffentlicht**).
- **Demo-LAN Live** hat einen Willkommensbeitrag mit Kommentaren und eine
  dringende Ankündigung an die Eingelassenen (Banner und Live-Hub). Sieh in der
  Konsole, wie **Dringlichkeit** und **Benachrichtigen** gesetzt sind.
- **Demo-LAN Rückblick** hat einen Nachbericht mit Kommentaren, **Demo-LAN
  Archiv** drei Beiträge, zwei davon archiviert, **Demo-LAN Ankündigung** einen
  Teaser und **Demo-LAN Planung** einen Entwurf, den niemand freigegeben hat.
  Der abgesagte **Demo-Turniertag** hat eine Absage-Mitteilung an die
  Angemeldeten.
- Lege eine eigene News an, plane sie für in zwei Minuten und sieh zu, wie sie
  live geht.

## Weiterlesen

- [Nachrichten (messaging)](messaging.md): wie eine Ankündigung zugestellt wird
- [Veranstaltung (event)](event.md), [Anmeldung (registration)](registration.md)
  und [Einlass (admission)](admission.md): woran ein Eintrag gebunden wird und
  wer als „Bestätigte Angemeldete“ bzw. „Ticketinhaber:innen“ zählt
- [Eine Brand einrichten](../03-brand-einrichten.md#fußzeile-seiten-und-menü):
  Seiten, Menü, Fußzeile
- Für Entwickler:innen:
  [`app-modules/content/SPEC.md`](../../../../app-modules/content/SPEC.md); warum
  ein Veröffentlichungsmodell mehrere Typen trägt:
  [ADR-0023](../../../decisions/0023-content-entry-with-typed-side-tables.md)
