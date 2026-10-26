# Hilfe und FAQ (faq)

Die Hilfeseite einer Brand: Kategorien mit Fragen und Antworten, durchsuchbar,
erreichbar unter `/help`. Was Teilnehmende immer wieder fragen (Anfahrt,
Mitbringen, Ticket verloren), beantwortet ihr einmal hier, statt jede Mail
einzeln.

**Pro Brand zuschaltbar** (Modul-Schalter, siehe
[Eine Brand einrichten](../03-brand-einrichten.md#module); den Schalter bedienen
nur Betreiber-Nutzer:innen).

## Wer damit arbeitet

- **FAQ-Redaktion** und **Brand Admin** pflegen Kategorien und Fragen. Bilder
  in Antworten lädt nur hoch, wer Medien verwalten darf: das kann **Brand
  Admin**, die **FAQ-Redaktion** nicht.
- Besucher:innen und Teilnehmende lesen und suchen.

Rollen vergibt der Betreiber, siehe
[Rollen und Benutzer:innen](../06-rollen-und-benutzer.md).

## Wo du es findest

- Konsole: **Hilfe › Hilfe/FAQ** (`/admin/faq`), sichtbar nur, wenn das Modul für
  die gewählte Brand an ist. Die Gruppe heißt in der Seitenleiste „Hilfe“.
- Öffentlich: `/help`, Seitentitel **Hilfe**. `/faq` und `/help/<kategorie>`
  leiten auf die Hilfeseite weiter.
- Einen Menüpunkt gibt es nicht von selbst. Lege einen Link auf `/help` unter
  **Inhalte › Menü** oder **Inhalte › Fußzeile** an.
- Im Support-Dialog (Knopf **Feedback**) steht „Hast du schon in der Hilfe
  nachgesehen?“ mit **Zur Hilfe**, sobald die Person mindestens eine Frage sehen
  darf.

## Wichtige Begriffe

- **Kategorie** — Überschrift mit **Beschreibung**; darunter stehen die Fragen.
- **Frage** und **Antwort** — die Antwort schreibst du in Markdown (Überschriften,
  Listen, Links, Tabellen; rohes HTML wird entfernt).
- **Link-Teil** — der Teil der Adresse, z. B. `/help#anfahrt`. Lässt du ihn leer,
  erzeugt Konventix ihn aus dem Titel bzw. der Frage. Fragen klappen beim
  Anklicken auf; **Link kopieren** in der geöffneten Frage gibt dir die Adresse
  zum Weitergeben.
- **Veröffentlicht** — ohne Haken ist eine Kategorie oder Frage ein **Entwurf**.
  Neues beginnt immer als Entwurf.
- **Sichtbar für** — **Alle** oder **Angemeldete Mitglieder der Brand**.
  Mitglieder-Fragen tragen auf der öffentlichen Seite die Marke **Nur
  Mitglieder**.
- **Reihenfolge** — mit den Pfeilen in der Tabelle festgelegt und mit
  **Reihenfolge speichern** gesichert.

## Typische Aufgaben

**Eine Frage veröffentlichen**

1. Öffne **Hilfe › Hilfe/FAQ** und lege mit **Neue Kategorie** eine Kategorie an:
   **Titel**, optional **Beschreibung**, **Veröffentlicht** ankreuzen,
   **Speichern**.
2. Klicke in der Kategorie auf **Neue Frage**: **Frage**, **Antwort** (Reiter
   **Schreiben** und **Vorschau**), **Sichtbar für**, **Veröffentlicht**,
   **Speichern**.
3. Rufe `/help` als Gast auf und prüfe das Ergebnis.

**Ein Bild in eine Antwort setzen** — **Bild einfügen**, danach die
**Bildbeschreibung** ausfüllen (sie ist der Alternativtext). Das Bild landet in
der Medienbibliothek der Brand.

**Reihenfolge ändern** — Pfeile in der Spalte **Reihenfolge**, dann
**Reihenfolge speichern**; das gilt für Kategorien (Übersicht) und für Fragen
(innerhalb der Kategorie).

## Gut zu wissen

- Eine Kategorie ohne sichtbare Frage wird ausgeblendet.
- Entwürfe und Mitglieder-Fragen stehen für Gäste weder auf der Seite noch in
  der Suche (**Hilfe durchsuchen**, `/help?q=`).
- Eine Änderung ist sofort auf `/help` zu sehen, auch für Gäste.
- Eine Kategorie zu löschen löscht alle ihre Fragen; Konventix fragt vorher nach.
- Antworten sind einsprachig (in der Sprache der Brand), und frühere Fassungen
  einer Antwort werden nicht aufbewahrt.
- Fragen aus einem anderen System, z. B. von Eventula, lassen sich über die
  Token-API einspielen, siehe [Erweiterungen](extensibility.md).

## Auf der Demo-Brand ausprobieren

- Öffne **Hilfe** auf der Demo-Brand (Menüpunkt **Hilfe**), ohne angemeldet zu
  sein: die Kategorien **Tickets und Anmeldung**, **Anreise und vor Ort** und
  **Turniere**, die veröffentlichten Fragen, die Suche und eine Antwort mit
  einem Bild.
- Melde dich als **Anna Demo** an. Es erscheint zusätzlich eine Frage nur für
  Mitglieder, gekennzeichnet mit **Nur Mitglieder**. (Die Zugangsdaten der
  Demo-Personen gibt dir, wer die Demo-Brand eingerichtet hat.)
- Konsole, **Hilfe › Hilfe/FAQ**: vier Kategorien mit zwölf Fragen. Dort siehst
  du auch die Entwürfe, die Besucher:innen nicht sehen: die Kategorie **Hinweise
  für die Crew** (Spalte **Status**) und eine Frage zu Gutscheinen (am fehlenden
  Haken in der Spalte **Veröffentlicht**). Veröffentliche sie oder lege eine
  eigene Frage an und prüfe `/help` danach.
- Öffne den Knopf **Feedback**: Der Hinweis auf die Hilfe erscheint, weil die
  Demo-Brand Fragen hat.

## Weiterlesen

- [Support (support)](support.md): was passiert, wenn die Hilfe nicht reicht
- [Erweiterungen (extensibility)](extensibility.md): Token-API für den Import
- [Eine Brand einrichten](../03-brand-einrichten.md#fußzeile-seiten-und-menü):
  Menü und Fußzeile
- Für Entwickler:innen:
  [`app-modules/faq/SPEC.md`](../../../../app-modules/faq/SPEC.md) und der
  [Entwurf des Moduls](../../../superpowers/specs/2026-10-15-faq-module-design.md)
