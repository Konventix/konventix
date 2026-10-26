# Demo-Brand und Testumgebung

Auf der Test-Instanz von Konventix läuft die Brand **Konventix Demo**. Sie ist für Organisator:innen gedacht, die Konventix vor der nächsten Veranstaltung kennenlernen und üben wollen. Diese Seite sagt dir, wie du hineinkommst, was dort zu finden ist und womit du anfangen kannst.

## Worum es geht

Die Demo-Brand zeigt jedes Modul in Benutzung. Zu jeder [Modul-Einführung](modules/README.md) gibt es dort einen Bildschirm mit Daten, die wie echte aussehen: Es gibt je Phase eine Veranstaltung, vom Entwurf bis zum Archiv, dazu Demo-Konten für Gäste, Helfer:innen und den Einlass.

Du darfst dort alles anklicken, ändern und löschen. Nichts davon ist echt: Namen, Orte, Bestellungen und Fotos sind ausgedacht, und es fließt kein Geld, denn bezahlt wird mit Stripe-Testkarten. Gib nie echte Zahlungsdaten ein.

## Zugang

- **Adressen:** Die Brand-Seiten liegen unter `https://demo.staging.sxlan.de`, die Admin-Konsole unter `https://admin.staging.sxlan.de/admin`.
- **Dein Konto:** In der Konsole arbeitest du mit deinem eigenen Konto, nicht mit einem Demo-Konto. Hast du noch keines, legst du es auf der Brand-Seite mit **Registrieren** an, sofern der Betreiber die Registrierung offen hat ([Erster Start](02-erster-start.md#betreibereinstellungen)), oder fragst den Betreiber. Wähle in der Konsole oben die Brand **Konventix Demo**.
- **Deine Rolle:** Die Rolle **Brand Admin** auf der Demo-Brand vergibt ein Operator Admin unter **Identität › Rollen**; manche von euch bekommen zusätzlich **Operator Admin** ([Rollen und Benutzer:innen](06-rollen-und-benutzer.md#rollen-vergeben)). Fehlt dir ein Menüpunkt, den eine Seite nennt, liegt es fast immer an der Rolle.
- **Was Brand Admin darf:** alles, was sich einer Brand zuweisen lässt, also Veranstaltungen, Anmeldearten, Bestellungen, Sitzplan, Personalplanung, Turniere, Inhalte und Support. **Nicht** dazu gehören Rollen vergeben, Module schalten, Hostnamen, Zahlungsanbieter (**Abrechnung**), Datenanfragen, Prüfprotokoll, API-Tokens und die Betreibereinstellungen ([Was nur dem Betreiber vorbehalten ist](06-rollen-und-benutzer.md#was-nur-dem-betreiber-vorbehalten-ist)). Wer das üben will, braucht **Operator Admin**.
- **Die Demo-Konten:** `<name>@demo.konventix.invalid`, Benutzername `demo-<name>` (also `demo-anna`), alle mit demselben Passwort. Es wird beim ersten Einspielen der Demo-Daten einmal ausgegeben; frag, wer sie eingespielt hat. Nimm zum Anmelden als Demo-Konto ein privates Browserfenster, dann bleibt dein eigenes Konto daneben angemeldet.
- **Mail:** Die Adressen `@demo.konventix.invalid` können nie Mail empfangen. Eine Mail an sie steht im Zustellprotokoll (**Nachrichten › Nachrichten**) als **Übersprungen**; Demo-Konten bekommen nie echte Post. Mails an echte Adressen, etwa an deine, landen nicht in echten Postfächern, sondern in einem Mailpit-Testpostfach der Instanz; frag den Betreiber nach dem Zugang ([Nachrichten](modules/messaging.md), [Mail](04-mail.md)).

## Die Veranstaltungen

Es gibt sieben Veranstaltungen. Ihre Daten liegen relativ zum Tag, an dem die Demo-Daten eingespielt wurden. Jede Beschreibung nennt, was du dort ansehen sollst.

| Veranstaltung | Phase | Das gibt es zu sehen | Probier das |
| --- | --- | --- | --- |
| **Demo-LAN Vorverkauf** | veröffentlicht, Verkauf läuft | Die Übungsveranstaltung: sieben Anmeldearten (**Early Bird** beendet, **Sitzplatz**, **10er Reihe**, **Besuch**, **Crew**, **Sponsor** nur auf Einladung, **Late Bird** noch nicht im Verkauf), Kontingente mit Auslastungsbalken, drei Rabatte, Bestellungen in jedem Zustand, Sitzplan mit gesperrter Insel G und reserviertem Orga-Tisch, Schichten, CS2-Voranmeldung, Programm, News, Support-Anfragen | Kauf als Frieda, Emils Überweisung, Bens Reihe, Schichten |
| **Demo-LAN Live** (mit dem Datum des Seeds) | läuft | Ein dreitägiges Wochenende, das gestern um 10:00 begann und morgen um 18:00 endet: 73 Anmeldungen mit 97 Tickets, rund 80 % schon eingelassen, CS2-Turnierbaum zur Hälfte gespielt, Rocket League mit Streitfall und Aufruf zum Spielen, Bestenliste, Programm mit „Jetzt / Gleich“, Shoutbox, dringende Ankündigung, Abholungen und Kasse, Wartelisten-Angebot | Einchecken, Ergebnis melden, Streitfall lösen |
| **Demo-LAN Rückblick** | abgeschlossen | Einlass-Verlauf (ein abgewiesener Wiedereinlass), beendete Turniere mit Platzierungen neben der Preisliste, öffentliche Galerie im Abschnitt **Fotos**, Nachbericht, Sponsoren, Dienstplan als Verlauf, Sperre von Tickets und Plätzen | Als Anna **Meine Tickets** öffnen: „Veranstaltung vorbei“ |
| **Demo-LAN Archiv** | archiviert | Kleine Historie: Anmeldungen, Einlass-Verlauf, ein beendetes Turnier, Galerie nur für Mitglieder, archivierte News | Die Galerie als Gast und als Anna vergleichen; den wartenden Kommentar freigeben |
| **Demo-LAN Ankündigung** | angekündigt | Teaser-Beitrag, Ticketarten sichtbar, aber nicht im Verkauf, veröffentlichter Sitzplan; weder Personalplanung noch Turnier-Interesse | Ein Verkaufsfenster setzen und sehen, was Gäste davon bemerken |
| **Demo-LAN Planung** | Entwurf, nicht gelistet | Entwurfs-Anmeldearten, unveröffentlichte Kopie des Sitzplans, Teams ohne Schichten, Entwurfs-Programm; nur in der Konsole sichtbar | Der sichere Übungsplatz: Anmeldearten anlegen, den Plan veröffentlichen |
| **Demo-Turniertag (abgesagt)** | abgesagt | 20 Anmeldungen und 12 bezahlte Bestellungen, 11 davon erstattet, eine noch bezahlt; eine Absage-Mitteilung an die Angemeldeten, abgesagtes Turnier und abgesagte Schichten, Veranstaltungsort **Demo-Turnhalle** (der Sitzplan ist trotzdem der veröffentlichte Saalplan der Demo-Halle) | Den Verlauf einer Absage nachverfolgen |

## Die Personas

Die sieben Demo-Konten zeigen je eine Sicht. Gäste und Spielende melden sich auf der Brand-Seite `https://demo.staging.sxlan.de` an; Clara und Hanna arbeiten in der Konsole unter `/admin` auf dem Admin-Host.

| Persona | Zeigt | Melde dich an und öffne |
| --- | --- | --- |
| **Anna Demo** | Gast mit eigenem Sitzplatz bei **Demo-LAN Live** (eingecheckt, Platz gewählt) und **Demo-LAN Vorverkauf**; öffentliches Profil, auf dem Sitzplan mit Namen; eine gelöste Support-Anfrage, ein erledigter Datenexport, Hinweise im Postfach. Ihr Ticket vom Vorverkauf wurde am Eingang von **Live** als Ticket einer anderen Veranstaltung abgewiesen | **Meine Tickets**, **Meine Support-Anfragen**, die Glocke, den Live-Hub `/live` |
| **Ben Demo** | Clan-Captain mit einer **10er Reihe** (10 Tickets) bei **Vorverkauf** auf Reihe B1 und bei **Live** auf Reihe C1, Reihengruppe **Bens Clan**: Ben und fünf Mitglieder sind benannt, zwei Einladungen offen (eine per Mail, eine per Link; sie laufen sieben Tage nach dem Einspielen ab), zwei Tickets noch ohne Namen; Team **Bens Clan** im Turnier | **Meine Anmeldungen** bei **Demo-LAN Vorverkauf** |
| **Clara Demo** | Helferin (Rolle **Helper**): bei **Live** auf einer Schicht am Infopoint, die zum Zeitpunkt des Einspielens läuft; bei **Vorverkauf** eine Schicht übernommen und eine zurückgegeben | **Personalplanung** |
| **David Demo** | Spieler mit eigenem Sitzplatz bei **Live** und **Vorverkauf**, Captain von **Team David** im CS2-Turnier bei **Live**: sein Viertelfinale hat die Meldung der Gegenseite und wartet auf seine; dazu die Voranmeldung zum CS2-Cup bei **Vorverkauf**, abgeschaltete Mails und eine Support-Anfrage zur Ergebnismeldung | **Meine Turniere** |
| **Emil Demo** | Käufer: ein **Early Bird** auf Rechnung, überfällig und gemahnt, dazu ein **Sitzplatz** mit offener Überweisung; Support-Anfrage zur Überweisung, abgelehnter Datenexport | **Meine Bestellungen** |
| **Frieda Demo** | frisches Konto ohne Tickets, Profil nur für Teilnehmende der Veranstaltung sichtbar; gedacht für einen Kauf mit der Stripe-Testkarte | die Veranstaltungsseite von **Demo-LAN Vorverkauf** |
| **Hanna Demo** | Einlass (Rolle **Entrance Staff**): angenommene Scanner-Schicht im Team Einlass bei **Live**, Tablets sind auf ihren Namen gekoppelt | die Konsole: Sie sieht nur, was der Einlass braucht |

Weitere Rollen wie die Support-Bearbeitung, die Crew-Leitung und die Redaktion haben Mitglieder, mit denen man sich nicht anmelden kann. Ihre Arbeit siehst du in den Listen.

## Übungen

Die Übungen folgen einer Veranstaltung von der Vorbereitung bis zum Veranstaltungstag. Jede verweist auf die Modulseite, die das Thema erklärt.

1. **Eine Anmeldeart mit Verkaufsfenster und Zahlungsarten anlegen** ([Anmeldung](modules/registration.md)). Üb auf **Demo-LAN Planung**: **Anmeldung › Anmeldearten › Neue Anmeldeart**, Veranstaltung und Name wählen, **Anlegen**. Setze auf der Seite der Anmeldeart den **Preis** (**Nettobetrag**, **Steuerklasse**), die **Zahlungsarten** ([Zahlungen](05-zahlungen.md)) und das **Verkaufsfenster** (**Verkaufsstart**, **Verkaufsende**), dann **Speichern**.
2. **Als Frieda mit einer Stripe-Testkarte kaufen** ([Verkauf](modules/commerce.md)). Öffne **Veranstaltungen › Demo-LAN Vorverkauf**, wähle bei **Sitzplatz** **Anmelden** und bestätige die Altersbedingung (16+). Löse im Warenkorb mit **Einlösen** den Rabattcode `DEMO10` ein, wähle **Karte, Apple Pay, Google Pay** und zahle mit `4242 4242 4242 4242`, einem beliebigen Datum in der Zukunft und einer beliebigen Prüfziffer. Danach steht die Bestellung unter **Meine Bestellungen**, das Ticket unter **Meine Tickets**, und in der Konsole unter **Verkauf › Bestellungen** ist sie bezahlt.
3. **Emils Überweisung buchen** ([Verkauf](modules/commerce.md)). **Verkauf › Bestellungen**, Bereich **Wartet auf Zahlung**, Emils **Sitzplatz**-Bestellung öffnen, **Zahlung buchen**. Seine überfällige Rechnung zeigt dir, wie **Erinnerung senden** und **Frist verlängern** aussehen.
4. **Bens Reihe betreuen** ([Einlass](modules/admission.md), [Ressourcen](modules/resources.md)). Als Ben öffnest du bei **Demo-LAN Vorverkauf** unter **Meine Anmeldungen** die beiden Tickets ohne Namen und gibst eines mit **Einladen** und **Link zum Kopieren erstellen** weiter (Mails an Demo-Adressen kommen nicht an). In der Konsole öffnest du über die Übersicht der Veranstaltung **Ohne Sitzplatz** und dort den Tab **Reihentickets**; er zeigt die Reihe, und mit **Reihe verschieben** probierst du einen Eingriff aus.
5. **Einen Platz wählen** ([Ressourcen](modules/resources.md)). Als Frieda nach Übung 2: **Meine Tickets**, **Platz wählen**. Gesperrte Insel G und Orga-Tisch lassen sich nicht wählen. Ändere den Platz mit **Platz ändern** und sieh in der **Planansicht** der Konsole nach.
6. **Den Sitzplan veröffentlichen** ([Ressourcen](modules/resources.md)). **Ressourcen › Sitzpläne**, den unveröffentlichten Plan von **Demo-LAN Planung** öffnen, **Prüfen**, **Speichern**, **Veröffentlichen**. Erst danach erreicht er Platzwahl und Planansicht.
7. **Am Eingang einchecken** ([Einlass](modules/admission.md)). Bei **Demo-LAN Live** in **Einlass** im Reiter **Check-in** eine Person suchen, die noch draußen ist, und einchecken; im **Protokoll** findest du die Scans samt abgewiesenen Codes. In **Teilnehmende** funktionieren **Einchecken** und **Auschecken** genauso.
8. **Einen Schichtwechsel durchführen** ([Personalplanung](modules/staffing.md)). Als Clara im Dienstplan von **Demo-LAN Vorverkauf** eine offene Schicht mit **Übernehmen** nehmen und eine andere mit **Zurückgeben** abgeben. Als Brand Admin zeigt **Nur Lücken**, wo jemand fehlt; füll die Lücke mit **Zuweisen**, und nimm eine Person mit **Austragen** wieder heraus.
9. **Ein Ergebnis eintragen und den Streitfall lösen** ([Wettbewerb](modules/competition.md)). Als David meldest du unter **Meine Turniere** das Ergebnis seines Viertelfinales. In der Konsole öffnest du unter **Wettbewerb › Wettbewerbe** bei **Demo-LAN Live** den Wettbewerb **Rocket League 2on2**, am Desk (**Turnierleitung**) den Streitfall, und entscheidest ihn mit Begründung. Das **Turnierboard** zeigt Pausen und den **Aufruf zum Spielen**.
10. **Eine News mit Zeitpunkt veröffentlichen** ([Inhalte](modules/content.md)). **Inhalte › Inhalte › Neuer Eintrag**, Typ **News**, Titel, **Anlegen**, Text schreiben und **Kommentare erlauben** ankreuzen. Trage bei **Veröffentlichen am (leer lassen für sofort)** einen Zeitpunkt in zwei Minuten ein und klicke **Veröffentlichung planen**. Danach erscheint der Beitrag unter **News**; gemeldete Kommentare landen unter **Plattform › Moderation**.
11. **Eine Support-Anfrage beantworten** ([Support](modules/support.md)). Alle Anfragen aus den Demo-Daten sind schon gesehen; den Status **Eingegangen** siehst du nur bei einer eigenen. Schick als Frieda über **Feedback** eine Meldung (nicht mit **Kauf betroffen**). In der Konsole öffnest du sie unter **Support › Support-Anfragen**, klickst **Mir zuweisen**, antwortest über **Wer das liest** mit **Antwort an die meldende Person** und **Zum Verlauf hinzufügen** und setzt sie auf **Erledigt**. Frieda liest die Antwort unter **Meine Support-Anfragen**.
12. **Eine Veranstaltung abschließen und die Sperre sehen** ([Veranstaltung](modules/event.md), [Einlass](modules/admission.md)). Lege über **Veranstaltung › Veranstaltungen › Neue Veranstaltung** eine eigene Übungsveranstaltung mit einer kostenlosen Anmeldeart (Berechtigung **Einlass**) an, trage einen Tag ein, **Veröffentlichen** und melde dich als Frieda an. Klicke dann **Starten** und **Abschließen**: Frieda kann ihr Ticket nicht mehr weitergeben und keinen Platz mehr ändern. Schließ dafür nie eine der sieben Demo-Veranstaltungen ab; das lässt sich nicht zurücknehmen.

## Gut zu wissen

- **Nichts setzt sich von selbst zurück.** Was du änderst oder löschst, bleibt so. Der Betreiber kann die Demo-Daten erneut einspielen; das ergänzt und lässt Vorhandenes unverändert, es ist kein Zurücksetzen. Auf einer Produktions-Instanz verweigert der Befehl seinen Dienst.
- **Die laufende Veranstaltung ist ein echtes Wochenende.** **Demo-LAN Live** läuft von gestern 10:00 bis morgen 18:00, gerechnet vom Einspielen. Was „jetzt“ läuft, etwa Claras Schicht, das Programm oder die wartenden Matches, stimmt nur um diesen Zeitpunkt. Ist die Veranstaltung zu Ende, schließt ein erneutes Einspielen (nur Betreiber) sie ab und legt eine frische **Demo-LAN Live** mit neuem Datum an. Die Wettbewerbe der alten Ausgabe stehen danach weiter auf **Läuft**; ihre GameOps-Sessions sind freigegeben.
- **Nicht eingespielt** ist, was dem ganzen Betreiber gehört: API-Tokens, Eskalation, Login-Anbieter, Mail-Einstellungen des Betreibers und DATEV. Der **Warteraum** ist eingerichtet, aber ausgeschaltet; die Module Newsletter und Erweiterungen sind auf der Demo-Brand aus.
- **GameOps erreicht nie einen echten Server.** Es gibt keine Spawnpoint- oder TMT2-Verbindung, nur drei Demo-Server, einer davon ausgeschaltet. Auf der Test-Instanz wird die laufende Session nach etwa zehn Minuten als ohne Lebenszeichen markiert (sie bleibt live), und die wartende scheitert zu ihrem Termin ([Spielbetrieb](modules/game-ops.md)).
- **Die Shoutbox vergangener Veranstaltungen verschwindet.** Die Nachrichten von **Demo-LAN Rückblick** und **Demo-LAN Archiv** werden 30 Tage nach dem Ende gelöscht, daher sind sie kurz nach dem Einspielen leer.
- **Mails und Fristen.** Mails an Demo-Adressen werden übersprungen. Das Wartelisten-Angebot bei **Live** gilt 48 Stunden ab dem Einspielen.
- **Die Instanz hat noch eine Brand,** die SXLAN-Test-Brand. Ihre Daten gehören nicht zur Übung; prüfe in der Konsole oben, auf welcher Brand du arbeitest, und lass sie in Ruhe, solange dir niemand etwas anderes sagt. Als Operator Admin änderst du mit Betreibereinstellungen, Fußzeile oder Rollen auch sie.
- **Für Entwickler:innen:** `php artisan konventix:seed --showcase` legt dieselbe Brand lokal auf `demo.localhost` an und braucht dafür rund anderthalb Minuten ([Entwicklung › Demo-Daten](../../development.md#demo-data)).

## Weiterlesen

- [Module im Überblick](modules/README.md): zu jedem Modul eine kurze Einführung
- [Grundbegriffe](01-grundbegriffe.md), [Erster Start](02-erster-start.md), [Eine Brand einrichten](03-brand-einrichten.md), [Mail](04-mail.md)
- [Zahlungen](05-zahlungen.md), [Rollen und Benutzer:innen](06-rollen-und-benutzer.md), [Rechtstexte und Datenschutz](07-rechtstexte-und-datenschutz.md)
