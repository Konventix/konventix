# Benachrichtigungen und Bereitschaft

Manche Ereignisse kann ein Mensch nicht übersehen dürfen: eine neue
Support-Meldung, eine fehlgeschlagene Zahlung, ein ausverkauftes Kontingent,
eine Zahlungsrückbuchung. Konventix schickt solche Betriebsmeldungen nicht an
alle auf einmal, sondern lässt sie eine **Kette** durchlaufen: erst die
Personen der ersten Stufe, und wenn niemand reagiert, nach einer Wartezeit die
der nächsten. Wer in Bereitschaft ist, kommt aus einem **Bereitschaftsplan**.
Das gilt für die ganze Instanz und liegt beim Betreiber.

Mails und Hinweise an Gäste, etwa Tickets oder Rechnungen, laufen nicht über
Ketten; sie beschreibt [Mail](04-mail.md). Auch die Alarme der Technik
(Überwachung, Alertmanager) sind ein eigenes System.

## Wo du es findest

Beides ist nur für Betreiber-Nutzer:innen sichtbar (Recht
`messaging.manage-notice-chains`; die Rolle **Operator Admin** hat es, ebenso jede Rolle, die bisher die Support-Eskalation einstellen durfte):

- **Nachrichten › Benachrichtigungsketten** (`/admin/notifications/chains`)
- **Nachrichten › Bereitschaft** (`/admin/notifications/on-call`)

Die alte Seite **Support › Eskalation** gibt es nicht mehr; ihr Link führt
auf die Benachrichtigungsketten mit der Meldungsart von Support.

## Wichtige Begriffe

- **Meldungsart**: eine Sorte Betriebsmeldung, die ein Modul anmeldet, etwa
  **Neue Support-Anfrage** oder die Commerce-Meldungen wie **Zahlung
  fehlgeschlagen**. Auf der Seite wählst du die Art, die du einstellen willst.
- **Kette** und **Stufe**: die Reihenfolge, in der Personen benachrichtigt
  werden. Stufe 1 kann sofort oder nach einer Verzögerung feuern (in Minuten
  nach dem Eingang), jede weitere Stufe 5 bis 10 080 Minuten nach der
  vorherigen, solange niemand reagiert hat. Höchstens zehn Stufen.
- **Ziele einer Stufe**: einzelne Personen, **Gruppen**, **Rollen** und **Wer in
  Bereitschaft ist**, in beliebiger Mischung (mindestens ein Eintrag). Rollen
  und Gruppen ändern, wer benachrichtigt wird, ohne dass du die Stufen
  änderst. Eine Stufe kann auf bestimmte Marken beschränkt sein; Meldungen
  anderer Marken überspringen sie.
- **Nachtpause**: Schalter je Stufe. Eine Stufe, die in die Zeit zwischen 22 und
  8 Uhr fiele, feuert um 8 Uhr; die Zeit zählt in der Zeitzone der Marke, bei
  Meldungen ohne Marke in der der Instanz.
- **Gruppe** (Benachrichtigungsgruppe): eine benannte Personenliste, die du in
  mehreren Stufen und Meldungsarten verwenden kannst. Löschst du eine Gruppe,
  verschwindet sie aus allen Stufen.
- **Zustellart** je Meldungsart: **Kette** (wie beschrieben),
  **Tageszusammenfassung** (die Meldung wird gesammelt und einmal täglich
  gemeldet), **Nur In-App** (Stufe 1 sieht sie sofort im Postfach, ohne Mail und
  ohne weitere Stufe) und **Aus** (nichts wird erfasst oder gesendet).
- **Quittieren**: Die erste Person, die auf **Quittieren** klickt, stoppt die
  weiteren Stufen. Die anderen Empfänger:innen sehen „Quittiert von … um …“.
- **Bereitschaft**: der Plan, wer wann erreichbar ist, und das Stufenziel **Wer
  in Bereitschaft ist**, das ihn beim Auslösen der Stufe nachschlägt.

## Wie eine Meldung abläuft

1. Ein Modul meldet etwas, zum Beispiel eine fehlgeschlagene Zahlung. Dieselbe
   Sache wird nur einmal gemeldet, egal wie oft das Modul sie erkennt.
2. Stufe 1 benachrichtigt ihre Personen per Mail und im Postfach der Konsole,
   sofort oder nach ihrer Verzögerung.
3. Reagiert niemand, folgt nach der Wartezeit Stufe 2, dann 3 und so weiter.
   Jede Person wird pro Meldung höchstens einmal benachrichtigt, auch wenn sie in
   zwei Stufen steht. Wer die Meldung nicht sehen darf, wird übersprungen und
   das steht im Verlauf.
4. Sobald jemand quittiert (oder bei Support auf die Meldung reagiert), folgen
   keine weiteren Stufen.

Den Verlauf mit Stufe, Zeit, Empfänger:innen, Übersprungenen und Quittung siehst
du bei der Meldung selbst, bei Support in der Karte **Benachrichtigt**.

## Ohne Einrichtung: die Standardketten

Solange du für eine Meldungsart nichts speicherst, gilt eine Standardkette; die
Seite zeigt sie als **Standardkette**.

- **Support**: Stufe 1 die Operator Admins, sofort. Stufe 2 die Support-Sichtung
  der Marke nach 240 Minuten, mit Nachtpause. Eine Meldung aus der Konsole hat
  nur Stufe 1.
- **Commerce** (alle Meldungsarten): Stufe 1 die Operator Admins, sofort. Stufe 2
  alle, die auf der Marke Produkte verwalten dürfen, nach 240 Minuten, mit
  Nachtpause.

Die Standardkette greift nur, bis du etwas Besseres speicherst. Für echte
Zahlungsprobleme lohnt sich das: Ohne eigene Kette erreichen sie zuerst nur die
Operator Admins.

## Typische Aufgaben

**Eine Kette einrichten**

1. Öffne **Nachrichten › Benachrichtigungsketten** und wähle die
   **Meldungsart**.
2. Wähle die **Zustellart**.
3. Klicke **Stufe hinzufügen**. Trage die Minuten ein (**Minuten nach dem
   Eingang der Meldung** bei Stufe 1, **Minuten nach der vorherigen Stufe** bei
   den weiteren), füge Personen, Gruppen, Rollen oder **Wer in Bereitschaft
   ist** hinzu und setze bei Bedarf die **Nachtpause**. Mit den Pfeilen
   änderst du die Reihenfolge.
4. Speichere. Die Seite warnt, wenn eine Stufe niemanden benachrichtigt oder
   jemand die Meldung auf der Marke nicht sehen dürfte.

Ein Vorschlag für Zahlungsmeldungen am Verkaufstag: Stufe 1 die Bereitschaft,
sofort. Stufe 2 die Gruppe „Verkaufsteam“ nach 30 Minuten. Stufe 3 alle Brand
Admins nach 240 Minuten, mit Nachtpause.

**Eine Gruppe anlegen**: Im Bereich **Benachrichtigungsgruppen** der Seite
**Gruppe hinzufügen**, einen **Gruppennamen** vergeben, Personen hinzufügen und
**Gruppe anlegen** klicken.

**Den Bereitschaftsplan pflegen**

1. Öffne **Nachrichten › Bereitschaft**. Oben zeigt **Jetzt in Bereitschaft**,
   wer gerade erreichbar ist und ob das Wochenmuster oder eine Ausnahme es
   bestimmt.
2. Trage im **Wochenmuster** je Wochentag Beginn, Ende und die Personen ein.
   Endet ein Zeitfenster zur Beginnzeit oder davor, läuft es über Mitternacht in
   den nächsten Tag. Speichere das Wochenmuster.
3. Lege unter **Ausnahmen** Tausch, Urlaub oder ein Eventwochenende an: Zeitraum
   und die Personen, die stattdessen in Bereitschaft sind. Eine Ausnahme ersetzt
   das Muster in ihrem Zeitraum und umfasst höchstens 366 Tage.
4. Prüfe die Karte **Lücken**: Sie zeigt, wann in den nächsten sieben Tagen
   niemand in Bereitschaft ist.

Die Zeiten gelten in der Zeitzone, die neben dem Raster steht: der, die die
meisten Marken des Betreibers teilen.

**Quittieren**: In der Glocke oder auf der Seite **Benachrichtigungen** bei der
Meldung auf **Quittieren** klicken, oder den Link in der Mail öffnen (er gilt
sieben Tage). Du kannst nur Meldungen quittieren, die du sehen darfst.

## Die Tageszusammenfassung

Bei der Zustellart **Tageszusammenfassung** gibt es keine Einzelmeldung. Um 8
Uhr in der Zeitzone der Marke geht eine einzige Mail an die Personen der Stufe
1. Gab es nichts zu berichten, kommt keine. So ist es für die Meldungsart
**Abgebrochene Checkouts** eingestellt: Anzahl und Summe der abgebrochenen
Checkouts des Vortags, dazu Käufer:innen, die mehrfach abgebrochen und danach
nichts gekauft haben, und ein Link auf die Liste ([Abgebrochene
Checkouts](modules/abandoned-checkouts.md)).

## Was eine Lücke bedeutet

Ist zum Zeitpunkt einer Stufe mit **Wer in Bereitschaft ist** niemand
eingetragen, gilt die Stufe als erreicht, ohne dass jemand benachrichtigt
wurde. Im Verlauf steht „Niemand war in Bereitschaft; die nächste Stufe folgte
sofort“, und die nächste Stufe folgt ohne Wartezeit. Eine Lücke heißt also nicht,
dass die Meldung verloren geht, aber sie verkürzt die Kette. Lass die Kette
nicht mit einer Stufe enden, die eine Lücke haben kann, sondern mit Personen oder
einer Rolle. Die Nachtpause einer Stufe gilt auch für das Ziel Bereitschaft.

## Gut zu wissen

- Eine geänderte Kette gilt für Stufen, die noch nicht gefeuert haben; was
  schon gesendet ist, bleibt im Verlauf.
- Bei Support gibt es keinen Quittieren-Knopf: Dort stoppt jede Reaktion (die
  Meldung ansehen, zuweisen, antworten, Status ändern) die Kette.
- Die Konfiguration von Ketten und Bereitschaft nach einem Update beschreibt
  für die Technik [`docs/operations.md`](../../operations.md#notification-chains-and-on-call-0370).

Zurück zur [Übersicht](README.md).
