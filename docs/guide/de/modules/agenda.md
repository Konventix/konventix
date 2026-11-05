# Agenda (agenda)

Agenda ist das veröffentlichte Programm einer Veranstaltung: was passiert wann und wo. Das Programm ist öffentlich, ohne Konto und ohne Ticket. Du pflegst Tracks, Orte und Programmpunkte, übernimmst Wettbewerbe ins Programm und kannst einen Programmpunkt zur Pause für die Turniere machen.

**Pro Brand zuschaltbar** (Modul-Schalter, siehe [Eine Brand einrichten](../03-brand-einrichten.md#module)). Ist das Modul aus, gibt es weder die öffentliche Programmseite noch den Editor.

## Wer damit arbeitet

- **Programme Editor** stellt das Programm zusammen und veröffentlicht es; **Brand Admin** darf das ebenfalls ([Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)).
- Alle anderen lesen: Gäste auf der Programmseite, eingelassene Teilnehmende zusätzlich in der Hub-Karte **Jetzt / Gleich**.

## Wo du es findest

- Konsole: Die Agenda hat keinen eigenen Menüpunkt. Auf der Übersichtsseite einer Veranstaltung öffnet der Knopf **Programm** den Editor.
- Öffentlich: `/events/<slug>/programm` mit Tagesauswahl, Spalten je Track und einer Listenansicht fürs Handy.
- Live-Hub (`/live`): die Karte **Jetzt / Gleich**. Den Platz der Karte legt die Orga im Hub-Layout fest (Knopf **Live-Hub** auf der Übersichtsseite).

## Wichtige Begriffe

- **Programmpunkt**: ein Eintrag mit Titel, Beschreibung, **Vortragende:r**, Track, Ort, Beginn und Ende. Er ist **Entwurf**, bis du ihn veröffentlichst.
- **Track**: eine Spalte des Programms (Bühne, Raum, Thema).
- **Ort**: ein Raum aus deiner eigenen Liste (z. B. „Halle 3“); alternativ eine **Ortsangabe** als Freitext.
- **Wettbewerb im Programm**: ein veröffentlichter Wettbewerb, den du in den Plan holst; er erscheint als Block ohne Ende, markiert **Turnier**.
- **Unterbricht Turniere**: macht einen Programmpunkt zur Pause für das Turnierboard.

## Typische Aufgaben

1. **Programm aufbauen:** Lege mit **Track hinzufügen** und **Ort hinzufügen** deine Spalten und Räume an und sichere sie mit **Tracks und Orte speichern**. Dann **Programmpunkt hinzufügen**: Titel, Track, Ort, Beginn, Ende, **Programmpunkt speichern**. Er bleibt Entwurf, bis du **Veröffentlichen** klickst.
2. **Etwas ändern oder absagen:** Veröffentlichte Punkte kannst du verschieben. Mit **Absagen** und einer Begründung bleibt der Punkt durchgestrichen im Programm stehen, damit niemand vergeblich kommt. **Programmpunkt löschen** entfernt ihn ganz; sag lieber ab, wenn ihn schon jemand gesehen hat.
3. **Turniere einbinden:** Im Bereich **Wettbewerbe** wählst du die Wettbewerbe aus, ordnest sie einem **Track** zu und sortierst sie. Mit **Wettbewerbe speichern** erscheinen sie im Programm. Die Startzeit kommt aus dem Wettbewerb.
4. **Pause für Turniere:** Beim Programmpunkt stellst du **Unterbricht Turniere** auf **Ganz** oder **Verlangsamt sie** (dann **Tempo (0,05–0,95)**). Das **Turnierboard** übernimmt die Pause.

## Gut zu wissen

- Ein Programmpunkt braucht mindestens Beginn oder Ende („ab 12:00“, „bis 08:00“). Eine Pause braucht beides und wirkt erst, wenn der Punkt veröffentlicht ist.
- Die öffentliche Programmseite gibt es nur für Veranstaltungen, die veröffentlicht sind, laufen oder abgeschlossen sind. Ohne Tage der Veranstaltung hat das Programm keine Gliederung.
- Alle Zeiten gelten in der Zeitzone der Veranstaltung, nicht in der der Lesenden.
- Wettbewerbe erscheinen erst, wenn sie veröffentlicht sind und eine Startzeit haben; ein abgesagter bleibt durchgestrichen stehen. Einzelne Matches kommen nie ins Programm.
- Entfernst du einen Track, bleiben seine Punkte ohne Spalte stehen; entfernst du einen Ort, behalten sie nur ihre Ortsangabe.
- Eine Schicht der [Personalplanung](staffing.md) ist kein Programmpunkt, auch wenn sie zur gleichen Zeit stattfindet.

## Per Skript oder mit Claude bearbeiten

Die Token-API (`/v1`) und die Claude-Verbindung können das Programm einer Veranstaltung bearbeiten: Tracks, Orte und die Wettbewerbs-Auswahl lesen und schreiben, Programmpunkte auflisten (mit Status), anlegen, ändern, veröffentlichen, absagen und löschen. Nötig ist nur die Rolle mit dem Recht `agenda.manage-agenda`, genau wie in der Konsole.

- **Tracks, Orte und Wettbewerbs-Auswahl werden immer als Ganzes ersetzt:** Was nicht genannt wird, wird entfernt (Programmpunkte auf einem entfernten Track oder Ort bleiben, ohne Track oder Ort). Mit `dryRun` lässt sich vorher prüfen, was passieren würde.
- Ein neuer Punkt ist ein Entwurf; erst **Veröffentlichen** macht ihn öffentlich, **Absagen** lässt ihn durchgestrichen mit Grund auf der Seite stehen. Ein veröffentlichter Punkt lässt sich nicht löschen, nur absagen.
- Jeder schreibende Aufruf steht im Prüfprotokoll (auch in der Konsole), mit dem Token oder der Person. Mit `dryRun` wird nichts gespeichert, nichts protokolliert und keine Turnierpause verändert. Es geht keine Mail oder Nachricht raus.

## Auf der Demo-Brand ausprobieren

- **Demo-LAN Vorverkauf**: Im Editor (Knopf **Programm**) siehst du die Tracks **Bühne**, **Turniere** und **Orga**, die Orte (Hauptbühne, Turnierbereich, Infopoint, Kaffeebar, Foyer, Haupthalle) und das dreitägige Programm: veröffentlichte und noch unveröffentlichte Punkte, einen abgesagten, einen Punkt „ab 10:00“ und einen „bis 09:00“, einen über Nacht und zwei, die Turniere unterbrechen (die Mittagspause ganz, die Pizza-Pause verlangsamt). Probiere **Veröffentlichen** und **Absagen**.
- **Demo-LAN Live**: Auf der Programmseite stehen die Punkte, die gerade laufen oder gleich folgen; dieselben zeigt die Hub-Karte **Jetzt / Gleich**. Die Pausen aus dem Programm erscheinen im **Turnierboard**.
- **Demo-LAN Rückblick** und **Demo-LAN Archiv** haben einen kurzen Verlauf mit einem abgesagten Punkt, **Demo-LAN Ankündigung** und **Demo-LAN Planung** nur Entwürfe, und der **Demo-Turniertag (abgesagt)** ein eintägiges Programm, das mit der Veranstaltung abgesagt wurde.
- Die Wettbewerbe der Veranstaltung kannst du im Bereich **Wettbewerbe** des Editors ins Programm holen.

## Weiterlesen

- [Wettbewerb (competition)](competition.md): Startzeiten und das Turnierboard
- [Veranstaltung (event)](event.md): Veranstaltungstage, Status und Live-Hub-Layout
- Für Entwickler:innen: [`app-modules/agenda/SPEC.md`](../../../../app-modules/agenda/SPEC.md)
