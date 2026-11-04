# Badges am Einlass

Das Badge eines Besuchers hat zwei Teile. Der erste ist ein **vorgedrucktes A6**
mit Lanyard: für alle gleich, von dir außerhalb von Konventix produziert. Der
zweite ist ein **Etikett** mit den persönlichen Angaben des Besuchers, das beim
ersten Check-in gedruckt und auf das A6 geklebt wird. Der Etikettendrucker ist
ein Raspberry Pi mit einem Dymo LabelWriter 550 (Etikett 101 × 54 mm). Der Pi holt
die Etiketten bei Konventix ab; Konventix verbindet sich nie mit ihm. Der Client
für den Pi liegt in einem eigenen Repository, `konventix/label-station`. Warum es
so gebaut ist: [ADR-0098](../../decisions/0098-badges-at-the-entrance.md).

Print@home gibt es nicht. Das PDF-Badge, das du in der Konsole für ein einzelnes
Ticket drucken kannst, ist eine andere Sache und bleibt bestehen.

- [Für Besucher:innen](#für-besucherinnen): Etikett, Vorschau, Verbinden
- [Für Organisator:innen](#für-organisatorinnen): Stationen, Spuren, welcher Drucker, Nachdrucke, das vorgedruckte A6

## Für Besucher:innen

### Das Etikett

Am Einlass bekommst du ein gedrucktes Etikett für dein Badge. Du wählst, was
darauf steht, vorher oder jederzeit, bis du eingecheckt bist; eine Frist gibt es
nicht.

1. Öffne im Kontomenü **Meine Tickets** und dann das Ticket (`/my/tickets/…`).
2. Schalte unter **Dein Badge-Etikett** ein, was gezeigt werden soll:
   **Benutzername**, **Name**, **Platz**, **Tickettyp**, **Social-Media-Namen**.
   Wähle **Speichern**.
3. Daneben siehst du die **Vorschau deines Badge-Etiketts**. Es ist dasselbe Bild,
   das gedruckt wird.

Gut zu wissen:

- Solange du nichts wählst, zeigt das Etikett Benutzername, Platz und Tickettyp.
  Name und Social-Media-Namen sind aus; du musst sie einschalten.
- Auf dem Etikett steht außerdem ein **QR-Code zu deinem Profil**. Er folgt dem
  Schalter **Benutzername**: Mit Benutzername an und gesetztem Benutzernamen hat
  das Etikett den QR-Code; mit Benutzername aus oder ohne Benutzernamen hat es
  keinen. Lege den Benutzernamen in deinem Profil fest.
- Der QR-Code auf dem Etikett **öffnet keine Tür**. Dein Einlass-Code bleibt auf
  deinem Ticket; er steht nicht auf dem Badge.
- Nur der Inhaber des Tickets kann wählen, nicht jemand, der es nur gekauft hat
  und verwaltet. Wechselt der Inhaber, beginnen die Einstellungen von vorn.
- Crew trägt dasselbe Badge und dasselbe Etikett. Der Tickettyp zeigt die Rolle,
  immer.
- Das Etikett wird beim ersten Check-in gedruckt. Kommst du später wieder herein,
  wird nichts neu gedruckt. Verlierst du das Badge, kann das Einlass-Team das
  Etikett nachdrucken.

### Verbinden

Scanne den QR-Code auf dem Badge einer anderen Person oder öffne ein Profil und
tippe auf **Verbinden**. Du musst angemeldet sein; wenn nicht, kommst du zur
Anmeldung und danach zurück zum Profil.

- Verbunden ist erst, wenn die andere Person annimmt. Sie wird in der App
  benachrichtigt („Möchte sich mit dir vernetzen“) und kann in ihren
  Benachrichtigungseinstellungen auch Mail für diese Hinweise einschalten.
- Die andere Person antwortet unter **Meine Kontakte** (Kontomenü):
  **Annehmen**, **Ablehnen** oder **Sperren**. Dort siehst du auch deine eigenen
  Anfragen und kannst eine offene **Zurückziehen**.
- Seid ihr verbunden, steht die Person in **Meine Kontakte**, gruppiert nach der
  Veranstaltung, auf der ihr euch getroffen habt („Getroffen bei …“), mit Link zum
  Profil und ihren **Social-Media-Namen**; sie sieht deine ebenso, auch wenn das
  Profil sie sonst verbirgt. Direktnachrichten gibt es nicht.
- **Entfernen** in **Meine Kontakte** beendet die Verbindung für euch beide.
  **Sperren** verhindert, dass die Person dich anfragen kann; sie erfährt es nicht.
- Ablehnen, Zurückziehen, Entfernen und Sperren schicken der anderen Person
  nichts. Nach einem Ablehnen kann sie 30 Tage nicht erneut anfragen und erfährt
  nur, dass es gerade nicht möglich ist. Pro Tag sind 30 Anfragen möglich.
- Ihr müsst beide Mitglied derselben Brand sein, und du musst das Profil sehen
  dürfen (dessen Sichtbarkeit gilt).

## Für Organisator:innen

Für Stationen, Spuren und Geräte brauchst du das Recht, Kontrollpunkte zu
verwalten (die Rolle **Einlass** hat es), für Nachdrucke das Recht, Badges zu
drucken (auch bei **Entrance Staff**). Öffne die Veranstaltung, dann **Einlass**.

### Eine Etikettenstation einrichten

1. Reiter **Etikettenstationen**, **Station hinzufügen**.
2. Fülle **Bezeichnung** aus (z. B. „Haupteingang, Drucker 1“), **Zugeordnet zu**
   (siehe nächster Abschnitt), **Drehung des Etiketts** (**90° (Dymo LabelWriter
   550)** für diesen Drucker) und, wenn du magst, **Gültig bis**. **Station anlegen**.
3. Ein Fenster zeigt **Token** und **Adresse** für den Raspberry Pi. Sie werden
   **nur einmal** angezeigt; trage sie in die Konfiguration des Clients ein
   (`konventix/label-station`). Ist das Token verloren, widerrufe die Station und
   lege eine neue an.
4. Probiere es mit **Testetikett drucken** (weitere Aktionen in der Zeile). Ein
   Testetikett hat Beispieldaten und gehört zu keinem Ticket.
5. Eine Station, die nicht mehr arbeiten soll, wird **widerrufen** (weitere
   Aktionen); sie hört mit ihrer nächsten Anfrage auf. Etiketten, die sie noch
   nicht abgeholt hat, werden nicht gedruckt.

Je Station siehst du, wann sie zuletzt gesehen wurde, die Zahl der offenen und
fehlgeschlagenen Aufträge und **Gültig bis**. Ein Auftrag, den niemand abholt,
verfällt nach 30 Minuten.

### Spuren, Scanner und Drucker

Ein großer Einlass hat oft mehrere Reihen von Scannern nebeneinander. Eine
**Spur** ist eine davon. Alles hier ist optional: ohne Spuren gehen alle Etiketten
eines Kontrollpunkts an dessen Drucker.

- Reiter **Kontrollpunkte**: an einem Tür-Kontrollpunkt **Spur hinzufügen** (und
  umbenennen oder löschen). Beim Löschen bleiben Scanner und Drucker bestehen; sie
  gehören danach wieder zum Kontrollpunkt als Ganzem. Ein Kontrollpunkt, an dem
  noch eine Etikettenstation steht, lässt sich nicht löschen; verschiebe oder
  widerrufe die Station zuerst.
- Reiter **Geräte**: Jeder Scanner hat eine **Spur**, die du aus den Spuren seines
  Kontrollpunkts wählst.
- Reiter **Etikettenstationen**: **Zugeordnet zu** kennt drei Antworten: **Ganze
  Veranstaltung**, ein Kontrollpunkt für **alle Spuren** oder Kontrollpunkt → Spur.
  Du kannst es in der Zeile ändern.

### Welcher Drucker bekommt ein Etikett

Wird jemand zum ersten Mal eingecheckt, entsteht ein Druckauftrag. Der Scanner,
an dem die Person gescannt wurde, entscheidet, wohin er geht:

1. Ein Drucker auf **der Spur des Scanners**, falls die Spur einen hat.
2. Sonst ein Drucker für **alle Spuren dieses Kontrollpunkts**.
3. Gibt es auch den nicht: ein Drucker auf irgendeiner Spur dieses Kontrollpunkts
   (das bekommt auch ein Check-in an einem Scanner ohne Spur).
4. Hat der Kontrollpunkt gar keinen Drucker: ein Drucker für die **ganze
   Veranstaltung**.
5. Gibt es keinen, wird nichts gedruckt. Ein Nachdruck bleibt möglich.

Ein Check-in am **Konsolen-Schalter** hat keine Tür. Er geht zuerst an einen
Drucker für die **ganze Veranstaltung**; hat die Veranstaltung keinen, an irgendeinen
Drucker der Veranstaltung, bei dem „Beim Check-in drucken“ an ist, mit derselben
Auswahl unter ihnen (online und am wenigsten belastet, sonst wartet er). Ein Drucker
mit ausgeschaltetem Schalter wird nie gewählt.

Wird ein Check-in an der Tür **rückgängig gemacht**, bevor sein Etikett abgeholt
wurde, verfällt dieses Etikett. Wird die Person erneut eingecheckt, entsteht es
dann. Ein Etikett, das schon abgeholt oder gedruckt wurde, bleibt.

Innerhalb eines dieser Schritte bekommt der Drucker das Etikett, der **online** ist
(er hat in der letzten Minute nach Arbeit gefragt) und die wenigsten Etiketten
wartend hat; bei Gleichstand der, der zuerst angelegt wurde. Ist keiner online,
wartet das Etikett beim am wenigsten belasteten, bis er zurück ist.

Zwei Regeln, die du kennen solltest:

- **Ein Etikett geht nicht zum nächsten Schritt weiter, wenn sein Drucker ausfällt.**
  Ein Drucker für die ganze Veranstaltung steht vielleicht am Infopunkt, und ein
  Etikett, das dort auftaucht, ist schlimmer als eines, das an der Tür wartet. Die
  einzige Ausnahme: Sind alle Drucker der Spur des Scanners offline, übernimmt ein
  Online-Drucker für alle Spuren desselben Kontrollpunkts. Der Drucker einer anderen
  Spur tut es nie.
- Soll eine Spur bei einem Druckerausfall weiterdrucken, stelle einen zweiten
  Drucker auf **alle Spuren** dieses Kontrollpunkts.

### Beim Check-in drucken

Der Schalter **Beim Check-in drucken** (Reiter **Etikettenstationen**, standardmäßig
an) gilt je Station. Ist er aus, druckt die Station nur Testetiketten und
Nachdrucke. Sind alle Drucker aus, die ein Etikett bekommen könnten, wird an diesem
Kontrollpunkt nichts gedruckt — Aus entscheidet und reicht das Etikett nicht weiter.

### Nachdrucke

Ist ein Badge verloren oder ein Druck fehlgeschlagen:

- Auf der Ticketseite in der Konsole **Etikett nachdrucken**, eine
  **Etikettenstation** wählen, **Etikett drucken**.
- In der Liste **Teilnehmende** macht die Zeilenaktion **Etikett nachdrucken**
  dasselbe für ausgestellte und zugewiesene Tickets. Sie erscheint, wenn die
  Veranstaltung eine nutzbare Station hat.

Ein Nachdruck geht an die Station, die du wählst, nicht nach den Regeln oben. Das
Etikett zeigt, was der Inhaber im Moment gewählt hat. Ein Nachdruck wird im
Badge-Verlauf als solcher geführt, sobald die Station ihn gedruckt hat.

### Die Spalte „Drucker“ und ihre Warnungen

Der Reiter **Etikettenstationen** hat eine Spalte **Drucker**. Sie zeigt, ob der
Drucker **Bereit**, **Druckt**, **Angehalten** oder **Unbekannt** ist, mit der
Client-Version und der Zeit der letzten Meldung. **Unbekannt** heißt: Der Client hat
nie gemeldet, wie ein älterer Client. Eine rote Warnung erscheint bei einer Station,
bei der Etiketten warten, während der Drucker **Angehalten** ist („Papier und
Statusleuchte des Druckers prüfen“) oder die Station seit drei Minuten nicht
gesehen wurde („Raspberry Pi und Netzwerk prüfen“). Die Überwachung des Betreibers
schlägt bei derselben Lage Alarm.

### Das vorgedruckte A6 gestalten

Konventix liefert **keine Vorlage** für das A6; du gestaltest und druckst es
außerhalb von Konventix. Zwei Dinge zum Einplanen:

- **Eine freie Fläche von etwa 103 × 56 mm** auf der Vorderseite. Das Etikett
  (101 × 54 mm) klebt quer auf dem 105 mm breiten A6, mit je etwa 2 mm Rand.
- **Die Rückseite** gehört dir: Informationen zur Veranstaltung und die
  veröffentlichte Agenda. Das Etikett klebt nur vorne.

Alle bekommen dasselbe A6, auch die Crew. Drucke keinen Einlass-Code darauf: Das
Badge wird offen getragen.

Der LabelWriter 550 nimmt nur Original-Dymo-Etiketten (er liest einen Chip in der
Rolle).

## Weiterlesen

- [Einlass](modules/admission.md), [Community](modules/community.md)
- Für den Betreiber: [`docs/operations.md`](../../operations.md) (Label stations)
- Für Entwickler: [ADR-0098](../../decisions/0098-badges-at-the-entrance.md)
