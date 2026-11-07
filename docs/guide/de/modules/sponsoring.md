# Sponsoring (sponsoring)

Sponsoring verwaltet die Sponsoren einer Brand und zeigt sie dort, wo Besucher:innen und Teilnehmende hinschauen: auf der Veranstaltungsseite, im Live-Hub, bei Wettbewerben, als Geber von Preisen und in zwei Seitenblöcken. Das Geld hinter einer Sponsoring-Vereinbarung (Angebote, Rechnungen) gehört nicht dazu; das ist Sache des Verkaufs.

**Pro Brand zuschaltbar** (Modul-Schalter, siehe [Eine Brand einrichten](../03-brand-einrichten.md#module)). Ist das Modul aus, zeigt nichts Sponsoren, auch kein Preis; die gespeicherten Daten bleiben erhalten.

## Wer damit arbeitet

- **Sponsor Manager** pflegt die Sponsoren, wählt sie für Veranstaltungen und Wettbewerbe aus und darf die Medienbibliothek ansehen, um ein Logo zu wählen (nur lesend; Hochladen braucht die Medien-Rolle). **Event Sponsors** darf nur auswählen, nicht pflegen. **Brand Admin** darf beides ([Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)).
- Wer Seiten bearbeitet, kann Sponsoren in die beiden Blöcke legen.
- Besucher:innen sehen die Logos und können die Website des Sponsors öffnen.

## Wo du es findest

- Konsole: **Sponsoring › Sponsoren**. An einer Veranstaltung öffnet der Knopf **Sponsoren** ihre Auswahl, am Wettbewerb der Link **Sponsoren** mit Anzahl.
- Öffentlich: Abschnitt **Sponsoren** auf der Veranstaltungsseite, Hub-Karte **Sponsoren**, auf Turnierseiten „Gesponsert von“, „Präsentiert von“ und bei Preisen „Gestiftet von“.
- Seiten-Editor (**Inhalte › Seiten**): die Blöcke **Sponsoren** und **Sponsor-Hero**.

## Wichtige Begriffe

- **Sponsor**: Name, Website, Logo in hell und optional dunkel, Beschreibung und der Schalter **Aktiv**. Sponsoren gehören der Brand.
- **Auswahl**: die geordnete Liste der Sponsoren einer Veranstaltung oder eines Wettbewerbs. Jede Veranstaltung wählt aus der Liste der Brand.
- **Sponsoren-Block**: eine geordnete Logoleiste mit **Überschrift (optional)** und **Logogröße** (**Klein** oder **Groß**).
- **Sponsor-Hero**: ein einzelner Sponsor, groß vorgestellt, mit eigenem Text oder seiner Beschreibung.
- **Gestiftet von**: ein Preis nennt seinen Sponsor.

## Typische Aufgaben

1. **Sponsor anlegen:** **Neuer Sponsor**, dann Name, Website und **Logo (heller Modus)** aus der Medienbibliothek der Brand (Querformat). Ein **Logo (dunkler Modus)** ist optional; ohne es gilt das helle in beiden Designs. Die **Vorschau** zeigt beide Hintergründe. **Speichern**.
2. **Für eine Veranstaltung auswählen:** Öffne an der Veranstaltung **Sponsoren**, füge unter **Weitere Sponsoren dieser Brand** mit **Hinzufügen** hinzu, sortiere mit „nach oben“/„nach unten verschieben“ und **Speichern**. Bei einem Wettbewerb geht es gleich über **Sponsoren** im Editor.
3. **Auf einer Seite zeigen:** Setze im Seiten-Editor den Block **Sponsoren** (Sponsoren wählen, **Logogröße**) oder **Sponsor-Hero** (**Vorgestellter Sponsor**, optional **Überschrift** und **Text**). Bei einem Preis nennst du den Sponsor unter **Gestiftet von**.

## Gut zu wissen

- Ein aktiver Sponsor wird gezeigt. Ein inaktiver bleibt verborgen, solange die Veranstaltung nicht beendet ist, und taucht danach wieder auf; so bleibt die Rückschau vollständig. Seitenblöcke zeigen nur aktive Sponsoren.
- „Beendet“ heißt: das geplante Ende der Veranstaltung ist vorbei, nicht der Status.
- Einen Sponsor löschst du erst, wenn keine Veranstaltung, kein Wettbewerb, kein Preis und kein Seitenblock ihn mehr nutzt. Deaktiviere ihn stattdessen.
- Ein Logo muss ein Bild sein und breiter als hoch.
- Ein abgesagter Wettbewerb zeigt seine Sponsoren auf seiner Seite weiter.

## Sponsoren per Skript oder mit Claude pflegen

Die Token-API (`/v1`) und die Claude-Verbindung können Sponsoren auflisten, anlegen, ändern und löschen sowie die Sponsoren einer Veranstaltung oder eines Wettbewerbs anzeigen und ersetzen. Die Rollen sind die der Konsole: **Sponsor Manager** (`sponsoring.manage-sponsors`) für die Sponsoren selbst, **Event Sponsors** (`sponsoring.select-event-sponsors`) für die Auswahl.

- Ein Logo ist **die ID einer Datei der Medienbibliothek**. Lade das Bild mit `POST /v1/brands/{brand}/media` hoch (ein Multipart-Formular mit `file` und optional `altText`; JPEG, PNG, GIF, WebP oder PDF bis 10 MB, kein SVG; braucht `platform.manage-media`), die Antwort enthält die ID. Oder liste die Bibliothek (`platform.view-media`, auf Wunsch nur Bilder, mit Größe und Querformat-Angabe jeder Datei) und wähle eine ID. Diese ID gibst du dann am Sponsor an. Claude kann keine Datei hochladen, die Token-API schon.
- Eine Auswahl wird **als Ganzes ersetzt**: Die Sponsoren, die du nennst, in dieser Reihenfolge, sind die Auswahl; jeder nicht genannte Sponsor fliegt aus ihr heraus (der Sponsor selbst bleibt). Lies die Auswahl zuerst und sende die vollständige Liste.
- Ein Sponsor, den noch eine Veranstaltung, ein Wettbewerb, ein Preis oder ein Seitenblock nutzt, lässt sich nicht löschen: Die API antwortet 409 `in_use`. Deaktiviere ihn stattdessen.
- Jeder Schreibzugriff steht im Prüfprotokoll, mit dem Token oder der Person als Akteur. Mit `dryRun` wird ein Schreibzugriff probiert und zurückgerollt: nichts wird gespeichert und nichts protokolliert.

## Auf der Demo-Brand ausprobieren

- Unter **Sponsoring › Sponsoren** stehen vier Sponsoren, **Hexatech**, **Northwind Energy**, **Byteforge** und **Pixelwerk**, das **Inaktiv** ist, alle mit Logo für hellen und dunklen Modus. Die **Vorschau** zeigt beide. Die Startseite zeigt sie im Block **Sponsoren**.
- Bei **Demo-LAN Rückblick** (beendet) sind Sponsoren ausgewählt, auch der inaktive Pixelwerk: Weil die Veranstaltung vorbei ist, erscheint er auf der Veranstaltungsseite. Wählst du ihn bei einer laufenden Veranstaltung aus, steht er mit dem Hinweis **Verborgen, solange die Veranstaltung nicht beendet ist** in der Auswahl und erscheint erst nach dem Ende.
- Bei **Demo-LAN Vorverkauf** ist einer der Preise von Hexatech gestiftet: Öffne den Wettbewerb und schau unter **Preise** auf **Gestiftet von**.

## Weiterlesen

- [Wettbewerb (competition)](competition.md): Preise und Sponsoren am Wettbewerb
- [Veranstaltung (event)](event.md): Veranstaltungsseite und Live-Hub
- [Inhalte (content)](content.md): Seiten und Blöcke bearbeiten
- Für Entwickler:innen: [`app-modules/sponsoring/SPEC.md`](../../../../app-modules/sponsoring/SPEC.md)
