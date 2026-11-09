# Badges am Einlass

Das Badge eines Besuchers hat zwei Teile. Der erste ist ein **vorgedrucktes A6**
mit Lanyard: für alle gleich, von dir außerhalb von Konventix produziert. Der
zweite ist ein **Etikett** mit den persönlichen Angaben des Besuchers, das beim
ersten Check-in gedruckt und auf das A6 geklebt wird. Der Etikettendrucker ist
ein Raspberry Pi mit einem Dymo LabelWriter 550 (Etikett 101 × 54 mm). Der Pi holt
die Etiketten bei Konventix ab; Konventix verbindet sich nie mit ihm. Der Client
für den Pi liegt in einem eigenen Repository, `konventix/label-station`. Warum es
so gebaut ist: [ADR-0098](../../decisions/0098-badges-at-the-entrance.md).

Seit 0.43 ist das A6 ein **PDF mit zwei Seiten, das du hochlädst** (Vorder- und
Rückseite, für alle gleich, ohne Personendaten). Du entscheidest je Brand, Event
und Ticketart, wer ein Etikett und wer ein A6 bekommt und wie das A6 ankommt:
als Download, vom Drucker am Einlass oder als Stapeldruck in der Konsole. Warum:
[ADR-0105](../../decisions/0105-badges-by-rule-and-an-uploaded-a6.md). Das alte
Konsolen-Badge mit eigenem Layout gibt es nicht mehr.

- [Für Besucher:innen](#für-besucherinnen): Etikett, Vorschau, Verbinden
- [Für Organisator:innen](#für-organisatorinnen): die Regeln, das A6-PDF, Stationen, Spuren, welcher Drucker, Nachdrucke
- [Für den Betreiber](#für-den-betreiber): die Regeln der Brand und die ersten Schritte nach dem Update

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

### Das A6-Badge

Bekommst du von deiner Orga ein A6, sagt deine Ticketseite es in einem Satz: ob
du es am Einlass vom Drucker oder von einem vorbereiteten Stapel bekommst, oder
ob du es herunterladen, ausdrucken und mitbringen sollst. Wo es einen Download
gibt, steht **Badge herunterladen** auf der Ticketseite, für den Inhaber und für
den, der das Ticket gekauft hat. Die Datei ist für alle gleich und enthält nichts
Persönliches.

Hat die Orga ein Feld auf **Immer** gestellt, siehst du es auf deiner Ticketseite
eingeschaltet und gesperrt; ein Feld auf **Nie** wird nicht angezeigt. Bekommt
dein Ticket nach den Regeln kein Etikett, gibt es keinen Etiketten-Abschnitt.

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

### Wer was bekommt: die Badge-Regeln

Tab **Badges und Etiketten** (Recht, Badge-Regeln zu verwalten; die Rolle
Einlass-Desk hat es). Für das Event, für **Crew** und für **jede Ticketart des
Events** (auch noch nicht verkaufte) wählst du, ob es ein **Etikett** gibt und ob
es ein **A6-Badge** gibt, und beim A6 die Wege: **Download**, **Drucker am
Einlass**, **Stapeldruck in der Konsole**. **Wie die Brand** oder **Wie das Event**
erbt. Die Übersicht oben zeigt, was für jede Ticketart gilt und von welcher Ebene
es kommt. Alles wird bei der Benutzung gelesen, eine Änderung wirkt also auch auf
schon verkaufte Tickets und schon wartende Aufträge.

**Etikettenfelder:** Mit **Etikettenfelder für dieses Event festlegen** bestimmst du
je Feld, ob es **Immer** auf dem Etikett steht, **Wahl des Besuchers** ist (mit
Voreinstellung) oder **Nie**. Der Profil-QR ist ein eigenes Feld und braucht
weiter einen Benutzernamen. Crew zeigt immer die Rolle.

**Das A6-PDF:** unter dem Formular **PDF hochladen**: zwei A6-Seiten (105 × 148 mm,
hoch oder quer, beide gleich ausgerichtet), für alle gleich. Das PDF des Events
geht vor dem der Brand; **PDF entfernen** fällt auf das der Brand zurück. Lass auf
der Vorderseite etwa 103 × 56 mm für das Etikett frei. Ein PDF, das mit einem
ganz aktuellen Design-Programm gespeichert wurde, kann abgelehnt werden („speichere
es erneut als PDF 1.4“). Auf Nicht-Produktion trägt jede Kopie den Aufdruck
**TESTSYSTEM**.

**Aus der Konsole:** Am Ticket druckt **A6-Badge drucken** auch dort, wo die Regeln
keines vorsehen (ein Hinweis sagt es vorher, und der Druck wird protokolliert). Die
Teilnehmerliste hat **Fehlende A6-Badges drucken** (jedes Ticket, dessen Regeln den
Weg Stapeldruck geben und das noch kein A6 hat) und **A6-Badges für diese Liste
drucken** (was die Liste mit Suche und Filtern zeigt): ein PDF, eine Kopie je
Ticket, Vorder- und Rückseite, fertig für Duplex, höchstens 300 auf einmal. Die
Ticketseite führt die ausgegebenen **Badges und Etiketten** auf: was, auf welchem
Weg, wann und ob es ein Nachdruck war.

**Am Einlass:** Mit dem Weg **Drucker am Einlass** erzeugt der erste Check-in auch
einen A6-Auftrag, aber nur für eine Station, deren Client meldet, dass er A6
druckt (ein Client bis Version 1.2.0 tut das nie), und nur solange der Besucher
noch kein A6 hat. Die Einlass-App zeigt nach dem Scan, was auszugeben ist („A6 vom
Drucker + Etikett“, „Nur Etikett“, „Nichts auszugeben“). Ein Scan trägt keine
Ticketart, deshalb zeigt die App für Crew die Crew-Antwort und für alle anderen die
Antwort, wenn sie für alle Ticketarten gleich ist; ein Check-in per Namenssuche
zeigt die der Ticketart.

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

### Der Tab Etikettenstationen warnt

Geben die Regeln keinem Ticket des Events ein Etikett, sagt der Tab
**Etikettenstationen** es oben: Die Stationen drucken dann beim Check-in nichts.

### Das vorgedruckte A6 gestalten

Konventix liefert **keine Vorlage** für das A6; du gestaltest es außerhalb von
Konventix und lädst es dann hoch (siehe die Badge-Regeln oben) oder druckst es
selbst und gibst es aus. Zwei Dinge zum Einplanen:

- **Eine freie Fläche von etwa 103 × 56 mm** auf der Vorderseite. Das Etikett
  (101 × 54 mm) klebt quer auf dem 105 mm breiten A6, mit je etwa 2 mm Rand.
- **Die Rückseite** gehört dir: Informationen zur Veranstaltung und die
  veröffentlichte Agenda. Das Etikett klebt nur vorne.

Alle bekommen dasselbe A6, auch die Crew. Drucke keinen Einlass-Code darauf: Das
Badge wird offen getragen.

Der LabelWriter 550 nimmt nur Original-Dymo-Etiketten (er liest einen Chip in der
Rolle).

## Für den Betreiber

- **Brand-Seite, Karte Badges und Etiketten:** die Regeln der Brand (nur der
  Betreiber kann sie speichern), die eigene Antwort für Crew, die Etikettenfelder
  und das A6 mit seinen Wegen, und das A6-PDF. Bis du sie speicherst, **ändert sich
  nichts**: Jeder Inhaber bekommt wie bisher ein Etikett, ein A6 gibt es nicht.
- Die Deployment-Einstellung `ADMISSION_BADGES_WITHOUT_RULES` (`today`, der
  Standard, oder `off`) bestimmt, was eine Brand ohne gespeicherte Regeln tut. Mit
  `off` bekommt niemand ein Etikett oder ein A6, bis die Regeln der Brand
  gespeichert sind. Speichere die Regeln der Brand, **bevor** du auf `off` stellst;
  siehe [`docs/operations.md`](../../operations.md) (Badges and labels).

## Weiterlesen

- [Einlass](modules/admission.md), [Community](modules/community.md)
- Für den Betreiber: [`docs/operations.md`](../../operations.md) (Label stations)
- Für Entwickler: [ADR-0098](../../decisions/0098-badges-at-the-entrance.md)
