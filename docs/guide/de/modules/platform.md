# Plattform (platform)

Die Plattform ist das Fundament von Konventix. Sie kennt die Brands und ihre Hostnamen, entscheidet, welche Module eine Brand nutzt, und liefert alles, was eine Brand nach außen zeigt: Seiten aus Blöcken, Menü, Fußzeile, Design und Medien. Außerdem hält sie die Admin-Konsole zusammen und betreibt den Live-Hub für Gäste vor Ort.

**Immer aktiv** — gehört zum Grundbestand jeder Brand und lässt sich nicht abschalten (siehe [Eine Brand einrichten](../03-brand-einrichten.md#module)).

## Wer damit arbeitet

- **Operator Admin**: Brands, Hostnamen, Module, **Betreiber**-Angaben, **Speicher**, Design-Katalog und Schriften.
- **Brand Admin**: Seiten, Menü, eigene Fußzeilen-Einträge, Medien und das Design der eigenen Brand. Die Standardrolle **Content Editor** deckt die News ab, nicht die Seiten.
- **Moderator**: arbeitet die **Moderation** ab (gemeldete Inhalte, Kommentare zur Freigabe).
- **Gäste** sehen das Ergebnis; eingelassene Gäste außerdem den Live-Hub.

Welche Seiten nur der Betreiber sieht, steht in [Rollen und Benutzer:innen](../06-rollen-und-benutzer.md).

## Wo du es findest

- **Plattform › Übersicht**, **Brands**, **Medien**, **Speicher**, **Betreiber**, **Moderation**.
- **Inhalte › Seiten**, **Menü**, **Fußzeile**.
- **Theming › Designs**, **Schriften**. Das Design einer Brand bearbeitest du über **Plattform › Brands** und dort **Design-Editor**.
- Öffentlich: die Startseite `/`, weitere Seiten unter `/pages/<slug>`, der Live-Hub unter `/live`.

## Wichtige Begriffe

- **Brand** — ein öffentlicher Auftritt mit eigenen Hostnamen, Design und Modulen ([Grundbegriffe](../01-grundbegriffe.md)).
- **Seite** und **Block** — eine Seite besteht aus Blöcken, z. B. **Kopfbereich**, **Karten**, **Text**, **Social-Media-Links**; andere Module liefern eigene, etwa **Veranstaltungs-Hero**, **Countdown**, **Ticketverkauf**.
- **Slug** — der Name in der Adresse; `home` ist die Startseite.
- **Design** — Farben, Form und Schriften einer Brand, in hellem und dunklem Modus.
- **Live-Hub** — die Übersicht für Gäste, die gerade eingelassen sind.

## Typische Aufgaben

**Eine Seite anlegen**

1. **Inhalte › Seiten › Neue Seite**: Brand, **Titel**, **Slug**, **Anlegen**.
2. Unter **Wer sie lesen darf** wählst du **Alle**, **Nur Mitglieder** oder **Nur Angemeldete**, hakst **Veröffentlicht** an, bei Bedarf **Im Menü anzeigen**, und baust die Seite unter **Blöcke** zusammen.
3. **Seite speichern**, mit **Seite ansehen** prüfst du das Ergebnis.

**Das Menü ordnen**

**Inhalte › Menü**, Brand wählen. Einträge sind „Seite“, „Link“ oder „Gruppe“ (eine Ebene); per Ziehen sortierst du um. Die Einträge der Module (etwa **Veranstaltungen**) stehen davor.

**Ein Bild hochladen**

**Plattform › Medien › Hochladen**: Brand, Datei, **Alternativtext (optional)**. Die Spalte **Verwendet von** zeigt, wo ein Bild steckt; **Löschen** entfernt es endgültig.

## Gut zu wissen

- Darf jemand eine Seite nicht lesen, bekommt die Person einen 404 statt einer Anmeldeaufforderung. **Nur Angemeldete** sind Personen mit bestätigter Anmeldung zu einer Veranstaltung der Brand.
- Öffentliche Seiten werden kurz zwischengespeichert: Änderungen kommen bei Gästen nach ein bis zwei Minuten an.
- Die Fußzeile des Betreibers erscheint auf jeder Brand und lässt sich pro Brand nicht überschreiben; eigene Einträge der Brand kommen danach.
- Schaltet der Betreiber ein Modul ab, verschwinden dessen Menüpunkte und Seiten für die Brand; die Daten bleiben.
- Der Live-Hub öffnet nur für eingelassene Gäste, solange ihre Veranstaltung läuft. Was er zeigt, bestimmst du je Veranstaltung unter **Live-Hub** ([Veranstaltung](event.md)).

## Auf der Demo-Brand ausprobieren

- Öffne **Inhalte › Seiten**: Die Seite `home` (Titel **Konventix Demo**) enthält Kopfbereich, **Veranstaltungs-Hero** mit Auslastungsbalken, Countdown, Ticketverkauf und Tickets für **Demo-LAN Vorverkauf**, Karten, die neuesten News, die Turniere, die Sponsoren und einen Galerie-Slider mit den Bildern von **Demo-LAN Rückblick**. Daneben liegen **Über die Demo-Marke** (`about`), **Sitzplan** (`seating`, mit dem Block **Öffentlicher Sitzplan**) und **Turniere** (`tournaments`).
- **Inhalte › Menü** zeigt die drei eigenen Einträge **Turniere**, **Sitzplan** und **Hilfe**. Davor stehen die Einträge der Module: Startseite, Veranstaltungen, News, Galerie und Shop.
- **Plattform › Brands › Konventix Demo**: Hostname, aktive Module (alle außer Newsletter und Erweiterungen) und im **Design-Editor** die eigene Akzentfarbe; Logo, Favicon und Banner liegen unter **Medien**.
- Melde dich als Anna Demo an ([Identität](identity.md)) und öffne `/live`, während **Demo-LAN Live** läuft.

## Weiterlesen

- [Eine Brand einrichten](../03-brand-einrichten.md), [Erster Start](../02-erster-start.md)
- [Veranstaltung](event.md), [Identität](identity.md), [Module im Überblick](README.md)
- Für Entwickler:innen: [`app-modules/platform/SPEC.md`](../../../../app-modules/platform/SPEC.md); zum „Warum“ der Modulschalter [ADR-0003](../../../decisions/0003-plugin-registration-vs-activation.md)
