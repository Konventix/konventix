# Rechtstexte und Datenschutz

> Dieses Kapitel erklärt die Funktionen, nicht die Rechtslage. Die Inhalte
> eurer Texte stimmt ihr mit eurer Rechtsberatung ab.

## Richtlinien

Teilnahmebedingungen, Widerrufsbelehrung und Datenschutzerklärung pflegst du
unter **Compliance › Richtlinien** (`/admin/policies`). Die Installation legt
alle drei als **Platzhalter** an; ersetze sie vor dem ersten Verkauf.

Verlinke in der Datenschutzerklärung im Abschnitt zu den Rechten betroffener
Personen das öffentliche Formular für Datenanfragen, `/privacy/request` (siehe
[Datenanfragen](#datenanfragen)). Platzhaltertexte, die vor 0.29.3 angelegt
wurden, nennen noch `/privacy/requests` — richtig ist `/privacy/request`.
Seit 0.29.3 verlinken außerdem die Fußzeile („Meine Daten anfragen“), die
Anmeldeseite und der Feedback-Dialog das Formular.

Texte des Betreibers gelten für alle Brands. Eine Brand übernimmt sie, solange
sie keine eigene Version veröffentlicht.

Jede Richtlinie hat **Versionen**:

1. **Neue Version** bzw. **Entwurf anlegen**, Text in Markdown schreiben
   (**Vorschau anzeigen** zeigt das Ergebnis).
2. **Gültig ab** setzen und **Entwurf speichern**. Ohne Datum lässt sich ein
   Entwurf nicht veröffentlichen.
3. **Diese Version veröffentlichen**. Ab dem Gültigkeitsdatum ist der Text
   unter seiner öffentlichen Adresse abrufbar, vorher antwortet sie mit 404.

Eine veröffentlichte Version ist festgeschrieben — Personen haben genau diesem
Text zugestimmt. Änderungen sind immer eine neue Version.

**Erfordert ausdrückliche Zustimmung:** Ist das für eine Richtlinie gesetzt,
muss jede Person einer neuen Version zustimmen, bevor sie weitermachen kann.
Veröffentlichst du eine neue Version, werden alle erneut gefragt — nutze das
für wesentliche Änderungen, nicht für Tippfehler.

## Impressum

Das Impressum ist eine normale Seite unter **Inhalte › Seiten**, verlinkt in
der **Fußzeile**. Wie die Mails es finden, steht unter
[Fußzeile, Seiten und Menü](03-brand-einrichten.md#fußzeile-seiten-und-menü).

## Datenschutz im Betrieb

- **Datenanfragen** (`/admin/subject-requests`) — Auskunfts- und
  Löschanfragen von Personen bearbeiten (siehe unten).
- **Aufbewahrung** (`/admin/retention`) — wie lange welche Daten aufbewahrt
  werden; Regeln legst du hier an und bearbeitest sie.
- **Prüfprotokoll** (`/admin/audit`) — wer in der Konsole was geändert hat.
  Nur Betreiber-Nutzer:innen sehen es.

### Datenanfragen

Personen stellen ihre Anfrage auf zwei Wegen: über das öffentliche Formular
unter `/privacy/request`, das jede Brand-Adresse bereitstellt und für das kein
Konto nötig ist, oder in den **Datenschutzeinstellungen** ihres Kontos. Beim
Formular bekommt die Person eine Mail mit einem Bestätigungslink (gültig 24
Stunden). Erst wenn sie ihn öffnet, beginnt die Anfrage und damit die
gesetzliche Frist.

Bearbeiten kannst du die Anfragen unter **Compliance › Datenanfragen**. Die
Liste zeigt je Anfrage die **Frist**. Brand-Teams sehen die Seite nicht; nur
Betreiber-Nutzer:innen bearbeiten Datenanfragen. In der Anfrage stehen dir zur
Verfügung:

- **Verteilung erneut auslösen** — fragt die Module noch einmal an, etwa wenn
  ein Modul erst nach dem Eröffnen dazugekommen ist,
- **Anfrage ablehnen** (mit Rechtsgrund),
- **Widerruf annehmen** — bei einem Widerruf einer Einwilligung,
- **Archiv herunterladen** — die gesammelte Auskunft zu einer Person.

Das Archiv ist nur begrenzt verfügbar (**Download verfügbar bis …**) und
enthält alle Daten der Person; gehe damit wie mit der Auskunft selbst um.

Zurück zur [Übersicht und Checkliste](README.md).
