# Einlass (admission)

Einlass regelt, wer vor Ort sein darf. Aus jeder bestätigten Anmeldung entstehen ein oder mehrere Tickets, eins pro Person: ein Zutrittsrecht mit Inhaber:in, Gültigkeit, QR-Code und Check-in-Verlauf. Das Modul kümmert sich um die Weitergabe der Tickets, den Check-in am Eingang, die Teilnehmendenliste und die Badges.

**Immer aktiv** — gehört zum Grundbestand jeder Brand und lässt sich nicht abschalten (siehe [Eine Brand einrichten](../03-brand-einrichten.md#module)).

## Wer damit arbeitet

- **Einlass** (Entrance Desk): Teilnehmendenliste, Check-in von Hand, Kontrollpunkte, Geräte, Protokoll.
- **Entrance Staff**: Protokoll einsehen, Badges drucken, Tickets zuweisen.
- **Brand Admin**: alles davon.
- **Käufer:innen** verwalten ihre Tickets und geben sie weiter, **Inhaber:innen** laden ihr Ticket herunter. Die Tür-App der Geräte braucht kein Benutzerkonto.

## Wo du es findest

- In der Übersicht einer Veranstaltung ([Veranstaltung](event.md)): **Einlass** mit den Reitern **Check-in**, **Kontrollpunkte**, **Einlassprüfungen**, **Geräte** und **Protokoll**, außerdem **Teilnehmende**.
- Die Tür-App der Geräte läuft unter `/entrance` auf der Brand-Adresse.
- Für Gäste: im Kontomenü **Meine Tickets** (`/my/tickets`). Jedes Ticket hat eine Seite mit QR-Code und Sitzplatz, dazu **PDF herunterladen**; die Weitergabe läuft über die Anmeldung unter **Meine Anmeldungen**.

## Wichtige Begriffe

- **Ticket** — das Zutrittsrecht einer Person; Zustände unter anderem **Nicht zugewiesen** und **Entzogen**.
- **Käufer:in** und **Inhaber:in** — wer gekauft hat und wer das Ticket hält. Käufer:innen verwalten die Tickets ihrer Anmeldung.
- **Kontrollpunkt** — ein Eingang, an dem Geräte einchecken, optional einer **Station** im Hallenplan zugeordnet.
- **Gerät** — ein Scanner oder Tablet, über einen Kopplungscode angemeldet.
- **Einlassprüfung** — eine Frage an jeden Gast, z. B. „Armband ausgegeben“; eine verneinte Prüfung wird festgehalten, der Gast kommt trotzdem herein.
- **Wiedereinlass** — die Regel der Veranstaltung, wie oft ein Ticket angenommen wird ([Veranstaltung](event.md)).

## Typische Aufgaben

**Ein Ticket weitergeben (Käufer:in)**

1. **Meine Anmeldungen**, Anmeldung öffnen. Bei jedem Ticket: **Das ist meins**, oder **Einladen** per E-Mail (**Einladung senden**) beziehungsweise per **Link zum Kopieren erstellen**.
   Das geht auch über **Meine Tickets**: Unter **Tickets, die du verwaltest** öffnet **Zuweisen** das Ticket, und ein Ticket ohne Inhaber:in bietet dort direkt dieselben beiden Möglichkeiten. Ist die Veranstaltung vorbei, wird keine Aktion mehr angeboten.
2. Die eingeladene Person öffnet den Link und wählt **Dieses Ticket übernehmen**. **Zurückziehen** nimmt eine Einladung zurück, **Zurücknehmen** das Ticket selbst, solange der Einlass es nicht angenommen hat.

**Den Eingang einrichten**

Öffne in der Übersicht der Veranstaltung **Einlass**.

1. Reiter **Kontrollpunkte**, **Kontrollpunkt hinzufügen**, bei Bedarf mit **Station**.
2. Reiter **Geräte**, **Gerät hinzufügen**: **Bezeichnung**, **Kontrollpunkt**, **Gültig bis**, **Gerät anlegen**. Den Kopplungscode scannst du mit dem Tablet; er wird nur einmal gezeigt.
3. Im Reiter **Einlassprüfungen** legst du Fragen für alle Gäste fest.

**Die Tür-App mit einer PIN sperren**

Ein Gerät kann für seine Tür-App eine PIN-Sperre bekommen, gedacht für Tablets, die unbeaufsichtigt stehen oder durch viele Hände gehen.

1. In **Einlass**, Reiter **Geräte**, das Menü der Zeile öffnen und **PIN-Sperre …** wählen.
2. Eine **PIN** aus 4 bis 8 Ziffern eingeben und die Leerlaufzeit wählen (**Nie**, 1, 5 oder 15 Minuten, standardmäßig 5). **Speichern**. Ohne PIN hat das Gerät gar keine Sperre.
3. Auf dem Tablet erscheint im Scan-Bildschirm der Knopf **Einlass sperren**, und der Einlass sperrt sich selbst, wenn für die Leerlaufzeit niemand etwas berührt, tippt oder scannt. Ein gesperrter Einlass zeigt nur das PIN-Feld: keine Kamera, keine Suche, keine Scanner-Eingabe. Die Synchronisierung läuft weiter, wartende Scans werden also noch hochgeladen.

- **Alle, die an diesem Einlass arbeiten, brauchen die PIN.** Es gibt eine PIN pro Gerät, nicht pro Person.
- Nach 5 falschen Eingaben wartet das PIN-Feld 30 Sekunden. Die Sperre bleibt nach einem Neuladen oder einem Neustart des Browsers bestehen.
- **PIN vergessen:** Im selben Dialog eine neue PIN setzen oder **PIN entfernen** wählen. Der Einlass übernimmt das bei der nächsten Synchronisierung; eine entfernte PIN entsperrt den Einlass von selbst. Ein Tablet ohne Verbindung behält bis dahin die alte PIN.
- Das Tablet prüft die PIN selbst, auch offline. Das hält Versehen und gelegentliche Fehlbedienung fern, ist aber **kein starker Schutz**: Wer entschlossen ist und das Tablet in der Hand hat, kommt daran vorbei. Auch das Verlassen des Browsers kann die App nicht verhindern; dafür gibt es die Bildschirmfixierung des Tablets.
- Die PIN-Sperre setzt voraus, dass die Tür-App über HTTPS geöffnet wird (wie im normalen Betrieb). Auf einer nicht gesicherten Seite kann sie die PIN nicht prüfen; der Einlass arbeitet dann ungesperrt und sagt das im Scan-Bildschirm.

**Von Hand einchecken**

In **Einlass** der Reiter **Check-in**: Ticket scannen oder per Name, E-Mail oder Ticketnummer suchen. Dasselbe geht in der Liste **Teilnehmende** mit **Einchecken** und **Auschecken**; dort gibt es auch **Als CSV exportieren** und **Liste drucken**.

**Badges, Etiketten und Spuren**

Das beim ersten Check-in gedruckte Etikett, Etikettenstationen, Spuren und Nachdrucke stehen in [Badges am Einlass](../10-badges-am-einlass.md). Der Reiter **Etikettenstationen** und, unter **Kontrollpunkte**, die Spuren gehören zu **Einlass**; die Ticketseite hat für den Inhaber **Dein Badge-Etikett**.

## Gut zu wissen

- Der Einlass fragt, ob ein Ticket gültig ist, nie, ob es bezahlt ist.
- Check-in geht nur an Tagen, die in der Veranstaltung unter **Tage** stehen.
- Ist die Veranstaltung abgeschlossen, archiviert oder abgesagt, können Käufer:innen Tickets nicht mehr zuweisen, einladen, zurücknehmen oder übernehmen und keinen Platz mehr ändern; sie sehen **Veranstaltung vorbei**. Das Team kann weiter korrigieren.
- Ein Ticket kann gesperrt sein (**Ticket gesperrt**), etwa wegen einer Turnieranmeldung; solange lässt sich die Inhaberschaft nicht ändern.
- **Widerrufen** sperrt ein Gerät sofort; noch nicht synchronisierte Scans gehen verloren.
- Ein Kontrollpunkt lässt sich nur löschen, solange kein Gerät und kein Check-in dazugehört. Liegt er an einer Abholstation, kann er mit **Abholungen hier übergeben** Vorbestellungen aushändigen ([Verkauf](commerce.md)).
- Hat ein Ticket kein Konto als Inhaber:in, öffnet sich der Live-Hub für niemanden.

## Auf der Demo-Brand ausprobieren

- Öffne bei **Demo-LAN Live** (läuft) **Einlass**: 73 Anmeldungen mit 97 Tickets, rund 80 % davon eingelassen, die übrigen noch draußen. Die **Kontrollpunkte** (Haupteingang, Infopoint, Abholung, Crew-Eingang) sind Stationen im Hallenplan zugeordnet; die Tablets unter **Geräte** sind gekoppelt, eines ist widerrufen, und eine **Einlassprüfung** fragt beim ersten Einlass nach dem Armband. Im **Protokoll** und in **Teilnehmende** siehst du die Scans von gestern und heute, Auscheck-Vorgänge, einen rückgängig gemachten Scan, drei unlesbare Codes und Check-ins an der Konsole. Anna ist eingecheckt; ihr Ticket vom Vorverkauf wurde hier als Ticket einer anderen Veranstaltung abgewiesen.
- Melde dich als Hanna an: Sie hat bei **Demo-LAN Live** eine angenommene Scanner-Schicht im Team Einlass, die Tablets sind auf ihren Namen gekoppelt, und sie sieht nur, was der Einlass braucht.
- Bei **Demo-LAN Vorverkauf** hat Ben eine 10er Reihe; unter **Meine Anmeldungen** sieht er seine zehn Tickets: sechs sind benannt, zwei haben offene Einladungen (eine per Mail, eine per Link; sie laufen sieben Tage nach dem Einspielen ab), zwei sind noch ohne Namen. Im Verlauf siehst du eine Rücknahme und einen Inhaberwechsel. Hier fragt eine **Einlassprüfung** an jedem Eingang nach der Taschenkontrolle.
- Bei **Demo-LAN Rückblick** (abgeschlossen) zeigt der Einlass einen abgewiesenen Wiedereinlass (Regel **Einmal pro Tag**), und du siehst die Sperre: Tickets lassen sich nicht mehr weitergeben. **Demo-LAN Archiv** hat ebenfalls einen Einlass-Verlauf.

## Weiterlesen

- [Anmeldung](registration.md), [Veranstaltung](event.md), [Ressourcen](resources.md) (Sitzplatz am Ticket)
- [Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)
- Für Entwickler:innen: [`app-modules/admission/SPEC.md`](../../../../app-modules/admission/SPEC.md); zum „Warum“ [ADR-0085](../../../decisions/0085-ticket-lock-and-ticket-holding.md), [ADR-0092](../../../decisions/0092-tickets-of-a-closed-event-are-locked-for-self-service.md)
