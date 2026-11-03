# Support (support)

Support ist der Weg, auf dem Menschen melden, dass etwas nicht stimmt oder
besser sein könnte. Ein schwebender Knopf auf jeder Seite öffnet ein kurzes
Formular, das die technischen Umstände gleich mitschickt. Das Team sichtet die
Meldung in der Konsole, antwortet und schließt sie. Es ist ein Meldekanal mit
Verlauf, kein Helpdesk-Produkt.

**Immer aktiv** (nicht abschaltbar, auch auf der Konsole selbst).

## Wer damit arbeitet

- Alle melden: Gäste, Teilnehmende, auch das Team in der Konsole.
- **Support Desk** und **Brand Admin** sichten und beantworten die Meldungen der
  Brand, auf der sie arbeiten (dazu eigene Meldungen aus der Konsole).
  **Operator Admin** sieht die Meldungen aller Brands der Instanz.
- Die Adresse der meldenden Person ist zunächst maskiert; sie zu sehen verlangt
  ein eigenes Recht, und jeder Blick wird protokolliert.

Rollen vergibt der Betreiber, siehe
[Rollen und Benutzer:innen](../06-rollen-und-benutzer.md).

## Wo du es findest

- Melden: der Knopf **Feedback** unten rechts auf jeder Seite (auf schmalen
  Bildschirmen nur als Symbol).
- Verfolgen: angemeldet unter **Meine Support-Anfragen** (`/my/support-requests`)
  im Kontomenü; als Gast über den Link in der Bestätigungsmail.
- Bearbeiten: Konsole, Gruppe **Support**: **Support-Anfragen**
  (`/admin/support-requests`, mit der Zahl offener Meldungen) und, nur für
  Betreiber-Nutzer:innen, **Nachrichten › Benachrichtigungsketten**: Wer bei einer
  neuen Meldung wann benachrichtigt wird, siehe
  [Benachrichtigungen und Bereitschaft](../09-benachrichtigungen-und-bereitschaft.md).

## Wichtige Begriffe

- **Worum geht es?** — mindestens ein Thema: **Kauf betroffen**, **Etwas ist
  nicht sichtbar**, **Etwas funktioniert nicht**, **Etwas sieht falsch aus**,
  **Vorschlag**.
- **Status** — **Eingegangen**, **Gesehen** (setzt Konventix, sobald jemand vom
  Team die Meldung öffnet), **In Bearbeitung**, **Erledigt**, **Wird nicht
  geändert**. Aus den beiden letzten geht es nur zurück nach **In Bearbeitung**.
- **Interne Notiz** und **Antwort an die meldende Person** — die Notiz bleibt im
  Team, die Antwort liest die meldende Person.
- **Bekanntes Problem** — eine Markierung, die allen, die gerade etwas melden
  wollen, einen Hinweis zeigt (**Das ist uns bekannt**).

## Typische Aufgaben

**Etwas melden** — Klicke **Feedback**, wähle unter **Worum geht es?** mindestens
ein Thema, beschreibe bei **Was ist passiert?** das Problem (mindestens 10
Zeichen) und klicke **Senden**. Gäste geben eine Adresse an, wenn sie Antwort
möchten. Hebe die Referenz (acht Zeichen, z. B. `A1B2C3D4`) aus der Bestätigung
auf. Was mitgeschickt wird, steht im Dialog unter **Was wir mit deiner Meldung
senden**.

**Eine Meldung bearbeiten**

1. Öffne **Support › Support-Anfragen**. Die Liste zeigt zunächst die offenen
   Meldungen; filtere nach **Status**, **Kategorien**, **Zuständig** oder
   **Bekanntes Problem**.
2. Öffne eine Meldung. In der Karte **Sichtung** setzt du den Status
   (angeboten werden nur erlaubte nächste Schritte), wählst unter **Zuständig**
   eine Person oder klickst **Mir zuweisen** und trägst bei **Externe Referenz**
   frei die Nummer aus eurem Tracker ein.
3. In der Karte **Die Meldung** wählst du bei **Wer das liest** ausdrücklich
   **Interne Notiz — nur für das Team, für immer** oder **Antwort an die meldende
   Person — sie wird sie lesen**, schreibst die **Nachricht** und klickst **Zum
   Verlauf hinzufügen**. Es gibt bewusst keine Voreinstellung.

**Ein Problem bekannt machen** — In der Karte **Sichtung** im Abschnitt **Bekanntes
Problem** den Haken setzen, den **Text des Hinweises** schreiben (ihn lesen
Fremde, nie die Worte der meldenden Person) und **Speichern**. Sobald die
Meldung geschlossen ist, verschwindet der Hinweis von selbst.

## Gut zu wissen

- Statusmails und Antworten gehen nur an Personen, die den Haken **Ich bin
  einverstanden, zu dieser Meldung kontaktiert zu werden.** gesetzt haben. Die
  Bestätigung nach dem Absenden gibt es auch ohne den Haken.
- Eine geschlossene Meldung (**Erledigt**, **Wird nicht geändert**) nimmt keine
  Antworten mehr an. Konventix löscht geschlossene Meldungen nach 180 Tagen (der
  Betreiber kann die Frist ändern); offene bleiben.
- Der Gastlink gilt 30 Tage; danach bietet die Seite **Schick mir einen neuen
  Link** an (du brauchst die Referenz, der Link geht an die gespeicherte Adresse).
- Meldungen mit **Kauf betroffen** können beim Betreiber einen Alarm auslösen;
  nutze sie zum Üben nur nach Absprache.

## Auf der Demo-Brand ausprobieren

- Melde dich als **Anna Demo** an und öffne **Meine Support-Anfragen**: Anna hat
  eine Meldung zu Problemen beim Check-in gestellt, sie ist erledigt, samt
  Verlauf. Auch Ben (Reihenticket), David (Ergebnismeldung) und Emil
  (Überweisung) haben je eine Meldung. (Die Zugangsdaten der Demo-Personen gibt
  dir, wer die Demo-Brand eingerichtet hat.)
- Konsole, **Support › Support-Anfragen**: zwölf Meldungen in allen fünf
  Kategorien, mit internen Notizen, Antworten und externen Referenzen; ein
  Mitglied mit der Rolle **Support Desk** hat sie bearbeitet. Zu **Demo-LAN
  Live** gehören Meldungen vom Event (Check-in, Sitzplatz, Ergebnismeldung, ein
  Gast am Handy, ein abgelehnter Vorschlag), zu **Demo-LAN Vorverkauf**
  Kaufprobleme (Überweisung, Reihenticket, Warenkorb als Gast, eine doppelt überwiesene Zahlung zu einer erstatteten Bestellung, die wieder
geöffnet wurde). Alle sind schon gesehen oder weiter
  bearbeitet; den Status **Eingegangen** siehst du bei einer eigenen Meldung.
- Eine Meldung ist als **Bekanntes Problem** markiert (der Saalplan lädt auf
  älteren Handys langsam): Öffne **Feedback** und suche, solange sie offen ist,
  den Hinweis **Das ist uns bekannt**.
- Stelle selbst eine Meldung (nicht mit **Kauf betroffen**) und bearbeite sie in
  der Konsole.
- Die **Benachrichtigungskette** für neue Meldungen (wen die Instanz wann
  benachrichtigt) gilt für die ganze Instanz und liegt beim Betreiber; ohne eigene
  Einstellung greift die Standardkette.

## Weiterlesen

- [Nachrichten (messaging)](messaging.md): wie die Mails der Meldung zugestellt
  werden; [Hilfe und FAQ (faq)](faq.md): was Besucher:innen vorher sehen
- [Compliance (compliance)](compliance.md): Datenanfragen, die der Dialog
  verlinkt
- [Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)
- Für Entwickler:innen:
  [`app-modules/support/SPEC.md`](../../../../app-modules/support/SPEC.md); warum
  Support immer an ist: [ADR-0063](../../../decisions/0063-support-is-always-on.md)
