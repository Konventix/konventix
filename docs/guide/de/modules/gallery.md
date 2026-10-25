# Galerie (gallery)

Die Galerie sammelt die Fotos einer Brand, etwa die Bilder der letzten LAN. Ihr
ladet Fotos hoch, schreibt Bildunterschriften, legt fest, wer eine Galerie sehen
darf, und veröffentlicht sie. Besucher:innen blättern durch ein Bilderraster,
öffnen ein Bild groß, liken und kommentieren es.

**Pro Brand zuschaltbar** (Modul-Schalter, siehe
[Eine Brand einrichten](../03-brand-einrichten.md#module); den Schalter bedienen
nur Betreiber-Nutzer:innen).

## Wer damit arbeitet

- **Gallery Editor** und **Brand Admin** legen Galerien an, laden Bilder hoch
  und veröffentlichen.
- **Moderator** und **Brand Admin** bearbeiten gemeldete Bilder und Kommentare.
- Besucher:innen und Teilnehmende schauen an. Liken und Kommentieren geht nur
  mit einem Konto. Was jemand sieht, hängt von der Sichtbarkeit der Galerie ab.

Rollen vergibt der Betreiber, siehe
[Rollen und Benutzer:innen](../06-rollen-und-benutzer.md).

## Wo du es findest

- Konsole: **Galerie › Galerien** (`/admin/galleries`), sichtbar nur, wenn das
  Modul für die gewählte Brand an ist.
- Auf der Brand: der Menüpunkt **Galerie** (`/gallery`); eine einzelne Galerie
  liegt unter `/gallery/<Adresse>`.
- Auf der Seite einer Veranstaltung, die zu Ende ist: der Abschnitt **Fotos**
  mit den Galerien, die dieser Veranstaltung zugeordnet sind.
- In eigenen Seiten: die Blöcke **Galerien** und **Galerie-Slider** im
  Seiten-Editor unter **Inhalte › Seiten**.

## Wichtige Begriffe

- **Entwurf** und **Veröffentlicht** — Eine neue Galerie ist ein Entwurf und nur
  in der Konsole zu sehen. Veröffentlichen geht erst mit mindestens einem fertig
  verarbeiteten Bild.
- **Sichtbar für** — **Alle**, **Mitglieder** (wer auf der Brand angemeldet ist)
  oder **Teilnehmende der Veranstaltung** (gültige Anmeldung, Ticket oder
  angenommene Schicht; dafür musst du eine **Veranstaltung** wählen). Wer eine
  Galerie nicht sehen darf, bekommt eine „nicht gefunden“-Seite.
- **Veranstaltung** — optional; ordnet die Galerie einer Veranstaltung zu.
- **Titelbild** — das Bild auf der Kachel; ohne Auswahl steht dort **Erstes
  Bild**.
- **Bildunterschrift** und **Alternativtext** — die Unterschrift sehen alle; der
  Alternativtext ersetzt das Bild für Screenreader.
- **Kommentare** — **Kommentare aus**, **Kommentare sofort sichtbar** oder
  **Kommentare nach Freigabe sichtbar**.

## Typische Aufgaben

**Eine Galerie anlegen und füllen**

1. Wähle **Galerie › Galerien › Neue Galerie**. Trage bei **Name** den Namen ein
   (die **Adresse** folgt ihm, bis du sie selbst änderst), wähle **Sichtbar für**,
   bei Bedarf die **Veranstaltung** und die Einstellung bei **Kommentare**, dann
   **Speichern**.
2. Jetzt erscheint der Abschnitt **Bilder**. Ziehe Fotos in die Fläche **Fotos
   hierher ziehen oder Dateien auswählen**. Erlaubt sind JPEG, PNG und WebP bis
   30 MB; HEIC-Fotos exportierst du vorher als JPEG. Ein Bild zeigt **Wird
   verarbeitet …**, bis es fertig ist.
3. Trage bei jedem Bild **Bildunterschrift** und **Alternativtext** ein. Ohne
   eigene Reihenfolge sortiert Konventix nach Aufnahmezeit; per Ziehen oder mit
   den Pfeilknöpfen legst du sie selbst fest.
4. Klicke in der Karte **Veröffentlichung** auf **Veröffentlichen**.

**Bilder aufräumen** — Markiere Bilder, dann **Auswahl entfernen** oder
**Auswahl verschieben** in eine andere Galerie derselben Brand (Auswahlliste
**Verschieben nach …**).

**Eine Galerie zurückziehen** — **Veröffentlichung zurücknehmen** macht sie
wieder zum Entwurf; Bilder und Kommentare bleiben erhalten.

## Gut zu wissen

- Hochladen können nur Personen mit der Galerie-Berechtigung, Teilnehmende nicht.
- Wechselt eine Galerie zwischen öffentlich und eingeschränkt (über **Sichtbar
  für** oder durch **Veröffentlichung zurücknehmen**), verschiebt Konventix die
  Bilddateien im Hintergrund (Status **Wird verschoben …**). Eingeschränkte
  Galerien sind nie über eine öffentliche Bildadresse erreichbar.
- **Löschen** entfernt die Galerie mit allen Bildern, Kommentaren und Meldungen
  endgültig.
- Gemeldete Bilder landen in der Moderation unter **Plattform › Moderation**;
  auf der Seite der Galerie führt ein Knopf mit der Zahl der offenen Meldungen
  dorthin.
- Der Abschnitt **Fotos** auf der Veranstaltungsseite erscheint erst, wenn die
  Veranstaltung vorbei ist.

## Auf der Demo-Brand ausprobieren

- Öffne im Menü **Galerie** die Galerie **Impressionen: Demo-LAN Rückblick**:
  sechs Bilder mit Unterschriften und Alternativtexten (bei einem fehlt nur die
  Unterschrift), das Titelbild ist das Finale, unter drei Bildern stehen
  Kommentare. Weil sie dieser Veranstaltung zugeordnet ist, zeigt der Abschnitt
  **Fotos** auf der Seite von **Demo-LAN Rückblick** sie; auf der Startseite
  läuft sie als Slider.
- **Demo-LAN Archiv** hat eine Galerie nur für Mitglieder (**Erinnerungen:
  Demo-LAN Archiv**), deren Kommentare erst nach Freigabe sichtbar werden: Als
  Gast siehst du sie nicht, angemeldet als **Anna Demo** schon. Ein Kommentar
  wartet unter **Plattform › Moderation** auf die Freigabe. (Die Zugangsdaten
  der Demo-Personen gibt dir, wer die Demo-Brand eingerichtet hat.)
- **Demo-LAN Live** hat die Galerie **Eindrücke von der Demo-LAN Live** als
  Entwurf, sichtbar für Teilnehmende, sobald du sie veröffentlichst.
- Konsole, **Galerie › Galerien**: Sieh dir an, wie Unterschriften,
  Alternativtexte, Titelbild und Reihenfolge der Rückblick-Galerie gesetzt sind.
  Lege dann eine eigene Galerie an, lade zwei, drei Bilder hoch, veröffentliche
  sie und nimm sie wieder zurück.

## Weiterlesen

- [Veranstaltung (event)](event.md) und [Plattform (platform)](platform.md):
  Veranstaltungsseite, Seiten-Editor, Medien, Moderation
- [Eine Brand einrichten](../03-brand-einrichten.md) und
  [Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)
- Für Entwickler:innen:
  [`app-modules/gallery/SPEC.md`](../../../../app-modules/gallery/SPEC.md);
  warum Bilder geschützt ausgeliefert werden:
  [ADR-0077](../../../decisions/0077-galleries-and-protected-media.md)
