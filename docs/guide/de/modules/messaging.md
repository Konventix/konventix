# Nachrichten (messaging)

Messaging verschickt, was Konventix Menschen mitteilt: Bestätigungen, Tickets,
Rechnungen, Ankündigungen, Hinweise im Postfach der App und auf Wunsch
Push-Nachrichten. Als Organisator:in siehst du, was rausgegangen ist, passt
Mailtexte an und gibst Adressen frei, die nicht mehr ankommen.

**Immer aktiv** (Kernmodul, kein Modul-Schalter).

## Wer damit arbeitet

- **Brand Admin** darf alles in der Gruppe **Nachrichten**; für eigene Rollen
  lassen sich die Rechte einzeln vergeben (Protokoll ansehen, Inhalte lesen,
  erneut senden, Vorlagen ändern, Absender verwalten, Sperrliste pflegen).
- Die Karte **Bounce-Postfach des Betreibers** auf **Mail-Einstellungen** sehen
  nur Betreiber-Nutzer:innen. Teilnehmende bedienen Glocke und Einstellungen
  selbst.

## Wo du es findest

Konsole, Gruppe **Nachrichten**:

- **Mail-Einstellungen** (`/admin/mail-settings`): Absender, Versandweg,
  Kontingent, Testmail, siehe [Mail](../04-mail.md)
- **Benachrichtigungsketten** (`/admin/notifications/chains`) und **Bereitschaft**
  (`/admin/notifications/on-call`), nur für Betreiber-Nutzer:innen, siehe
  [Benachrichtigungen und Bereitschaft](../09-benachrichtigungen-und-bereitschaft.md)
- **Nachrichten** (`/admin/messages`): das Zustellprotokoll
- **Nachrichtenvorlagen** (`/admin/messages/templates`)
- **Sperrliste** (`/admin/suppressions`)

Auf der Brand, angemeldet: die Glocke in der Kopfzeile, die Seite
**Benachrichtigungen** (`/notifications`) und die
**Benachrichtigungseinstellungen** (`/settings/notifications`).

## Wichtige Begriffe

- **Kanal** — **E-Mail**, **In der App** (Glocke und Postfach) oder
  **Push-Benachrichtigung** (auf dem Gerät).
- **Thema** — Art der Nachricht, z. B. **Ankündigungen**,
  **Zahlungserinnerungen**, **Antworten auf meine Kommentare**. Teilnehmende
  stellen je Thema die Kanäle ein.
- **Status** im Protokoll — **Eingereiht**, **Zurückgehalten**, **Gesendet**,
  **Fehlgeschlagen**, **Unzustellbar (Bounce)**, **Gesperrt** (nicht versandt; der
  Grund steht dabei, z. B. **Abbestellt** oder **Auf der Sperrliste**),
  **Übersprungen** (**Adresse kann nie Mail empfangen**) und **Nicht zugestellt
  (Allowlist)**.
- **Anpassung** — dein eigener Text für eine Vorlage, je Brand und Sprache.
- **Sperrliste** — Adressen, an die eine Brand nichts mehr schickt. Konventix
  trägt sie nach einem endgültigen oder wiederholten weichen Bounce ein; das dafür
  nötige Bounce-Postfach richtet der Betreiber ein.

## Typische Aufgaben

**Prüfen, ob eine Mail angekommen ist**

1. Öffne **Nachrichten › Nachrichten**, suche die Adresse (**E-Mail der
   Empfänger:in suchen …**) und filtere bei Bedarf nach **Status**, **Kanal** oder
   **Vorlage**.
2. Öffne die Zeile: Die Karte **Zustellung** zeigt Kanal, Vorlage, Versuche,
   Zeitpunkte und den Grund. Die **Gerenderte Mail** siehst du nur mit dem Recht,
   Inhalte zu lesen.
3. **Erneut senden** schickt eine neue Kopie. Das geht nicht, solange die
   Nachricht noch unterwegs ist (**Eingereiht**, **Zurückgehalten**), nicht bei
   **Übersprungen** und nicht, solange die Empfänger:in gesperrt ist.

**Einen Mailtext anpassen**

1. Öffne **Nachrichten › Nachrichtenvorlagen** und die gewünschte Vorlage
   (Suche nach Schlüssel oder Modul).
2. Wähle die Sprache. Der **Standard** und **Deine Anpassung** (mit **Betreff**
   und **Text**) stehen nebeneinander. Erlaubt sind einfache Platzhalter wie
   `{{ $name }}` sowie Bedingungen und Schleifen auf Feldern der Nachricht, sonst
   nichts.
3. Prüfe die **Vorschau** (mit Beispieldaten) und speichere mit **Anpassung
   speichern**. **Auf Standard zurücksetzen** macht es rückgängig.

**Eine Adresse freigeben** — Suche sie in der **Sperrliste**, klicke **Sperre
aufheben** und bestätige. Tu das erst, wenn das Postfach wieder funktioniert.

**Als Teilnehmer:in** — Hinweise liest du über die Glocke oder die Seite
**Benachrichtigungen** (**Alle als gelesen markieren**, **Gelesene archivieren**;
Reiter **Posteingang** und **Archivieren**). In den
**Benachrichtigungseinstellungen** wählst du je Thema die Kanäle und speicherst
mit **Einstellungen speichern**; Push schaltest du pro Gerät mit **Auf diesem
Gerät aktivieren** ein.

## Gut zu wissen

- Manche Themen, etwa normale Ankündigungen, werden bis zu 30 Minuten gesammelt
  und, wenn mehrere zusammenkommen, als eine Sammelnachricht zugestellt; zwischen
  22 und 8 Uhr (Zeitzone der Person) warten sie bis 8 Uhr. Dringende Nachrichten
  umgehen Sammelzeitraum und Ruhezeiten.
- Pro Stunde und Tag darf nur eine begrenzte Zahl Mails hinaus. Der Rest steht
  auf **Zurückgehalten** und geht automatisch weiter, siehe [Mail](../04-mail.md);
  Massenmails wie Ankündigungen nutzen nur einen Teil davon.
- Auf Testsystemen gehen Mails nur an Adressen der Allowlist; alle anderen stehen
  als **Nicht zugestellt (Allowlist)** im Protokoll. Frag den Betreiber, welche
  Adressen erlaubt sind.

## Auf der Demo-Brand ausprobieren

- **Nachrichten › Nachrichten**: Das Protokoll der Demo-Brand enthält
  Nachrichten in jedem Status, auch zwei echte Bounces. Einer davon hat die
  Adresse eines Mitglieds unzustellbar gemacht (**Identität › Benutzer:innen**,
  Filter **Unzustellbar**). Mails an die Demo-Adressen stehen als
  **Übersprungen** da, denn diese Adressen können nie Mail empfangen. Filtere
  nach **Status** und öffne je eine Nachricht, um Grund, Versuche und die Mail
  zu sehen.
- **Nachrichtenvorlagen**: Drei Vorlagen sind angepasst (die Sprache trägt den
  Zusatz „angepasst“): `registration.confirmed`, `support.request-received` und
  `messaging.announcement`. Vergleiche **Standard** und **Deine Anpassung**,
  ändere den Text in der **Vorschau** und setze ihn zurück.
- **Sperrliste**: vier Einträge, eine harte, eine weiche und eine
  Beschwerde-Sperre sowie eine bereits aufgehobene.
- **Mail-Einstellungen**: Die Demo-Brand sendet über den Standardversand der
  Anwendung; **Testmail an mich senden** schickt dir eine Probe. Die
  Mail-Einstellungen des Betreibers gehören nicht zur Demo.
- Melde dich als **Anna Demo** an: In der Glocke liegen Hinweise im Postfach.
  Als **David Demo** siehst du in den **Benachrichtigungseinstellungen**, wie
  jemand Mails abgeschaltet hat. (Die Zugangsdaten der Demo-Personen gibt dir,
  wer die Demo-Brand eingerichtet hat.)

## Lesen per Skript oder mit Claude

Die Token-API (`/v1`) und die Claude-Verbindung können lesen, und nur lesen: das Versandprotokoll (an wen eine Mail ging, welche Vorlage, Status und Zeiten, nie Betreff oder Text), die Sperrliste, die Vorlagenliste (Schlüssel und ob deine Marke sie überschrieben hat, nie der Text) und das Mailkontingent. Die Rollen sind die der Konsole: `messaging.view-message-log` für das Protokoll, `messaging.manage-suppression-list`, `messaging.manage-message-templates` und `messaging.manage-sender-identity` für die anderen drei. Auf diesem Weg kann nichts gesendet, erneut gesendet, aufgehoben oder bearbeitet werden, und keine Einstellung des Mailservers ist lesbar.

- Protokoll und Sperrliste zeigen E-Mail-Adressen, wie die Konsole. Über Claude wird jeder dieser Lesezugriffe im Prüfprotokoll festgehalten, mit dir und der Anwendung, nicht mit den Daten.

## Weiterlesen

- [Mail](../04-mail.md): Versandweg, Absender, Kontingent, Testmail
- [Benachrichtigungen und Bereitschaft](../09-benachrichtigungen-und-bereitschaft.md):
  Ketten, Quittieren und Bereitschaftsplan für Betriebsmeldungen (nur Betreiber)
- [News und Ankündigungen (content)](content.md) und
  [Support (support)](support.md): zwei Module, die Nachrichten auslösen
- [Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)
- Für Entwickler:innen:
  [`app-modules/messaging/SPEC.md`](../../../../app-modules/messaging/SPEC.md);
  warum so zugestellt wird:
  [ADR-0041](../../../decisions/0041-messaging-delivery-model.md); Bounces:
  [ADR-0084](../../../decisions/0084-bounces-are-collected-from-a-bounce-mailbox.md)
