# Veranstaltung (event)

Eine Veranstaltung ist der Termin, auf den bei euch alles hinausläuft: mit Name, Zeitraum, Ort und einem Lebenslauf von „Entwurf“ bis „Archiviert“. Anmeldungen, Tickets, Sitzplan, Turniere und Schichten hängen alle an einer Veranstaltung. Dieses Modul pflegt die Veranstaltung selbst, ihre Veranstaltungsorte und die öffentlichen Seiten dazu.

**Immer aktiv** — gehört zum Grundbestand jeder Brand und lässt sich nicht abschalten (siehe [Eine Brand einrichten](../03-brand-einrichten.md#module)).

## Wer damit arbeitet

- **Brand Admin** legt Veranstaltungen und Veranstaltungsorte an, bearbeitet sie, veröffentlicht, sagt ab und archiviert. Das Modul bringt keine eigene Standardrolle mit; für weniger Rechte braucht es eine eigene Rolle ([Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)).
- **Besucher:innen** sehen die öffentliche Liste, die Veranstaltungsseite und die Seite des Veranstaltungsorts und übernehmen den Termin in ihren Kalender.

## Wo du es findest

- **Veranstaltung › Veranstaltungen** (`/admin/events`): die Liste. Ein Klick auf den Namen öffnet die **Übersicht** mit den Statusknöpfen und den Bereichen **Bearbeiten**, **Live-Hub**, **Teilnehmende**, **Einlass**, **Kasse** und, je nach eingeschalteten Modulen, **Programm**, **Personalplanung**, **Sponsoren**, **Shoutbox**.
- **Veranstaltung › Veranstaltungsorte** (`/admin/venues`).
- Öffentlich: **Veranstaltungen** im Brand-Menü (`/events`, getrennt nach **Demnächst** und **Vergangen**), `/events/<slug>` und `/venues/<slug>`.
- Zwei Blöcke für Seiten: **Veranstaltungs-Hero** und **Countdown** ([Plattform](platform.md)).

## Wichtige Begriffe

- **Status** — Entwurf, Angekündigt, Veröffentlicht, Läuft, Abgeschlossen, Archiviert, Abgesagt.
- **Slug** — der Name in der Adresse, z. B. `demo-lan-vorverkauf`; **Alter Slug (Weiterleitung)** leitet Links eines früheren Systems um.
- **Sichtbarkeit** — **Öffentlich** (steht in der Liste) oder **Nicht gelistet** (nur per Link erreichbar, in jedem Status, auch als Entwurf).
- **Tage** — die einzelnen Veranstaltungstage; **Tag endet um** hält den Live-Hub über Mitternacht offen.
- **Wiedereinlass** — wie oft ein Ticket angenommen wird: **Unbegrenzt**, **Einmal pro Tag** oder **Nur einmal**.
- **Live-Hub** — die Seite für eingelassene Gäste während der Veranstaltung (`/live`); Karten und Reihenfolge legst du hier fest.

## Typische Aufgaben

**Eine Veranstaltung anlegen und veröffentlichen**

1. **Neue Veranstaltung**: Brand, **Name**, **Slug**, Beginn (**Beginnt am**, **Beginnt um**), Ende (**Endet am**, **Endet um**) und **Zeitzone** eintragen, **Anlegen**.
2. Auf der Bearbeiten-Seite **Beschreibung**, **Banner** und **Ticketbild** setzen, unter **Tage** jeden Veranstaltungstag eintragen (**Tag hinzufügen**) und unter **Veranstaltungsorte** einen Ort mit **Zuweisen** zuordnen. **Änderungen speichern**.
3. In der Übersicht **Veröffentlichen**; zum bloßen Anteasern erst **Ankündigen**.

**Durch die Veranstaltung führen**

Zum Beginn **Starten**, danach **Abschließen**, später **Archivieren**. Die Übersicht zeigt nur die Knöpfe, die im aktuellen Status möglich sind und die deine Rolle erlaubt. Jeder Wechsel öffnet erst einen Dialog, der die Veranstaltung, ihr Datum und die Folgen nennt; der Fokus liegt auf **Abbrechen**, ein versehentliches Enter oder ein zweiter Klick löst also nichts aus. Bei **Abschließen**, **Veranstaltung absagen** und **Archivieren** musst du zusätzlich den Namen der Veranstaltung eintippen (Groß- und Kleinschreibung und Leerzeichen am Rand zählen nicht); **Veranstaltung absagen** fragt dort auch nach dem Grundcode. Liegt der Beginn beim **Starten** mehr als einen Tag entfernt, warnt der Dialog mit dem Datum auf der Uhr der Veranstaltung („beginnt am 20. November, in 15 Tagen“); die Warnung hindert dich nicht, absichtlich früher zu starten. Kein Wechsel verschickt eine Mail.

Ein versehentlicher Start lässt sich mit **Start zurücknehmen** (bei **Läuft**) zurücknehmen: Die Veranstaltung ist wieder **Veröffentlicht**, bereits erfasste Check-ins bleiben. **Abschließen**, **Absagen** und **Archivieren** lassen sich nicht zurücknehmen.

**Einen Veranstaltungsort pflegen**

**Neuer Veranstaltungsort**, dann **Bearbeiten**: Adresse, **Koordinaten** von Gebäude und Eingang (damit **In Karten öffnen** funktioniert), **Hinweise zum Zugang**, **Parkplätze**, **Ladezonen**, **Öffnungszeiten**, **Bilder**. Die öffentliche Seite des Ortes ist erreichbar, solange mindestens eine zugeordnete Veranstaltung öffentlich erreichbar ist.

## Gut zu wissen

- Ein Entwurf ist öffentlich nicht erreichbar (außer **Nicht gelistet**). **Veröffentlichung zurücknehmen** führt zu **Angekündigt**, nicht zurück zum Entwurf.
- **Abschließen** gibt es bei **Läuft**; eine schon beendete, nie gestartete Veranstaltung lässt sich auch aus **Angekündigt** oder **Veröffentlicht** in einem Schritt abschließen.
- Abgesagte Veranstaltungen bleiben mit dem Hinweis **Abgesagt** in der Liste und werden nicht wieder aktiv; mit **Archivieren** legst du sie wie eine abgeschlossene Veranstaltung ab. Eine Absage beendet weder den Verkauf noch erstattet sie Geld: Verkaufsfenster und Bestellungen pflegst du selbst ([Anmeldung](registration.md), [Verkauf](commerce.md)).
- Ist eine Veranstaltung abgeschlossen, archiviert oder abgesagt, können Käufer:innen Tickets nicht mehr weitergeben und Plätze nicht mehr ändern; das Team kann weiter korrigieren ([Einlass](admission.md)).
- Zeiten gelten als Ortszeit in der **Zeitzone** der Veranstaltung. Der Check-in funktioniert nur an Tagen, die unter **Tage** stehen.
- Der **Veranstaltungs-Hero** zeigt mit **Auslastungsbalken anzeigen** den Anteil belegter Plätze; ohne Platzgrenze oder bei nicht öffentlicher Veranstaltung erscheint nichts.

## Auf der Demo-Brand ausprobieren

- Öffne **Veranstaltung › Veranstaltungen**: Jede Phase hat eine eigene Veranstaltung, von **Demo-LAN Planung** (Entwurf, nicht gelistet) über **Demo-LAN Ankündigung** und **Demo-LAN Vorverkauf** bis **Demo-LAN Live** (läuft; der Name trägt das Datum des Einspielens), **Demo-LAN Rückblick** (abgeschlossen), **Demo-LAN Archiv** und **Demo-Turniertag (abgesagt)**. Die Beschreibung sagt jeweils, was du dort ansehen sollst. Beim abgesagten Turniertag siehst du den Hinweis **Abgesagt** und kannst die Veranstaltung **Archivieren**.
- Öffne **Veranstaltungsorte › Demo-Halle** (Stralsund): Koordinaten, Hinweise zum Zugang, Parkplätze, Ladezonen und Öffnungszeiten; auf der öffentlichen Seite führt **In Karten öffnen** zur Halle. Der zweite Ort ist die **Demo-Turnhalle** (Greifswald) des Turniertags.
- Als Anna Demo ([Identität](identity.md)) siehst du den Live-Hub während **Demo-LAN Live**; seinen Aufbau stellst du unter **Live-Hub** der Veranstaltung ein. Bei **Demo-LAN Rückblick** steht der **Wiedereinlass** auf **Einmal pro Tag**.

## Weiterlesen

- [Plattform](platform.md) (Seiten und Blöcke), [Anmeldung](registration.md), [Einlass](admission.md)
- [Grundbegriffe](../01-grundbegriffe.md), [Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)
- Für Entwickler:innen: [`app-modules/event/SPEC.md`](../../../../app-modules/event/SPEC.md); zum „Warum“ der Sperre nach Veranstaltungsende [ADR-0092](../../../decisions/0092-tickets-of-a-closed-event-are-locked-for-self-service.md)
