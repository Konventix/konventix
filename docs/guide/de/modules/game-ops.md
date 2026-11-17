# Spielbetrieb (game-ops)

Spielbetrieb kümmert sich um die Technik hinter einem Match. Für Counter-Strike 2 kann er kurz vor dem angesetzten Spiel einen Server mieten (bei **Spawnpoint**), das Match im Turnierwerkzeug **TMT2** mit beiden Teams anlegen, den Endstand an den Wettbewerb melden und den Server zurückgeben. Geht etwas schief, landet das Match bei der Turnierleitung. Das Modul ist bewusst spielspezifisch und hängt ganz an [Wettbewerb](competition.md).

**Pro Brand zuschaltbar** (Modul-Schalter, siehe [Eine Brand einrichten](../03-brand-einrichten.md#module)). Ist es aus, laufen Turniere normal weiter; es wird nur nichts gemietet oder eingerichtet.

## Wer damit arbeitet

- **GameOps Operator** pflegt Spielkatalog und Game-Server und betreut die Sessions. **Brand Admin** darf dasselbe, nur die Verbindungen nicht.
- Die **Verbindungen** zu Spawnpoint und TMT2 pflegen nur Betreiber-Nutzer:innen: Sie enthalten Zugangsdaten, die man nicht an Brands weitergibt ([Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)).
- Spielende sehen Adresse und Passwort ihres Servers auf der Match-Seite (**Gameserver**) und in der Hub-Karte **Nächste Spiele**.

## Wo du es findest

- Konsole: **Spielbetrieb › Spielkatalog**, **Spielbetrieb › GameOps-Verbindungen** (nur Betreiber), **Spielbetrieb › Game-Sessions** und **Spielbetrieb › Game-Server**.
- Das Spiel einer Disziplin wählst du unter **Wettbewerb › Disziplinen** (Felder **Spiel** und **Spielmodus**).

## Wichtige Begriffe

- **Spiel** und **Modus**: ein Eintrag im Spielkatalog mit Varianten (z. B. 5v5), je mit **Teamgröße** und **Server** (woher die Server kommen: ein Spawnpoint-Server, ein freier Server aus dem Katalog oder keiner). Ein Spawnpoint-Modus hat zusätzlich **Spawnpoint-Vorlage** und **Server-Laufzeit (Sekunden)**; ein Spawnpoint- oder Katalog-Modus hat einen **Vorlauf (Minuten)**.
- **Verbindung**: wo die Brand Server mietet (Spawnpoint) und Matches einrichtet (TMT2).
- **Session**: der Server-Lauf zu genau einem Match. Stationen: **Wartend**, **Server wird geholt**, **Wird eingerichtet**, **Live**, **Beendet**; dazu **Storniert** und **Braucht die Turnierleitung**.
- **Game-Server**: ein eigener Server, den du mit Adresse und Passwörtern bereithältst; der Desk hängt ihn bei Bedarf an ein Match.
- **Vorlauf**: so viele Minuten vor dem Spiel holt das Modul den Server.

## Typische Aufgaben

1. **Spiel anlegen:** Klicke im **Spielkatalog** auf **Neues Spiel** (Name, Slug, **Engine**) und trage beim Spiel mit **Modus hinzufügen** die Varianten ein. Danach wählst du Spiel und Modus in der Disziplin.
2. **Eigenen Server hinterlegen:** Klicke unter **Game-Server** auf **Neuer Server** (Name, **Spiel**, **Adresse**, **Port**, **Zuschauer-Port (TV)**, Passwörter). Mit **Deaktivieren** nimmst du ihn aus der Auswahl, ohne ihn zu löschen.
3. **Eine Session betreuen:** Öffne unter **Game-Sessions** das Spiel. Je nach Lage bietet die Seite **Server jetzt starten**, **Erneut versuchen**, **Manuellen Server anhängen** (aus dem Katalog oder getippt), **Trotzdem einrichten**, **Server freigeben** und **Session aufgeben**. Das Freigeben oder Aufgeben eines laufenden Matches fragt vorher nach.
4. **Den Ablauf ohne gemieteten Server proben:** Lege auf Staging oder der Demo-Brand einen Wettbewerb mit einem CS2-Spiel an und setze ein Match an. Öffne es unter **Game-Sessions** und klicke **Manuellen Server anhängen**; wähle einen Server aus dem Katalog (auf der Demo-Brand **Demo-CS2 Server 1**) oder tippe die Daten. Der Server braucht ein RCON-Passwort. Das Modul richtet das Match darauf ein, und sobald die Session **Live** ist, sehen die Spielenden den Abschnitt **Gameserver** mit dem Join-Link ([Wettbewerb](competition.md#ein-match-spielen)). Das klappt nur, wenn die Brand eine **TMT2-Verbindung** hat. Ohne sie scheitert die Session mit „No TMT2 connection is configured for this brand“ und steht auf **Braucht die Turnierleitung**. Die Demo-Brand hat bewusst keine; ob Staging eine hat, weiß, wer die Betreiber-Verbindungen pflegt. Ohne TMT2 probst du alles außer dem Server-Teil: Wähle für den Wettbewerb ein Spiel mit der Engine **Ohne Server-Steuerung**, dann gibt es keine Session, und Melden, Bestätigen, Streitfall und Chat laufen wie am Turniertag.

## Gut zu wissen

- Ein Modus mit **Spawnpoint-Server (Lease)** braucht beide Verbindungen und eine **Spawnpoint-Vorlage**. Ein Modus mit **Freier Server aus dem Katalog** nimmt einen freien, aktiven CS2-Server aus dem Katalog der Brand (einen dem Event zugewiesenen zuerst) und braucht nur die TMT2-Verbindung; sind alle belegt, wartet das Match und wird jede Minute neu versucht. Ein Modus mit **Ohne Server, von Hand gespielt** bekommt keine Session. Sonst hängst du Server von Hand an (**Manuellen Server anhängen**).
- **Erneut versuchen** behält einen von Hand angehängten oder vom Katalog gegebenen Server und richtet das Match darauf neu ein; nur ein Spawnpoint-Server wird zurückgegeben und neu angefragt.
- Es gibt zwei **Engines**: `cs2` mit automatischen Servern und **Ohne Server-Steuerung**. Spiele der zweiten Art haben keine Session und keinen Server pro Match; Ergebnisse werden von Hand gemeldet oder eingetragen.
- Alle im Team brauchen ein verknüpftes Steam-Konto. Fehlt eines, wartet die Session mit „Spieler ohne verknüpftes Steam“ auf die Turnierleitung; **Trotzdem einrichten** schickt sie weiter.
- Ein Match, dessen Termin mehr als eine Stunde zurückliegt, startet nicht mehr von selbst („Zu spät für den automatischen Start“); der Desk kann es noch starten.
- Was der Server meldet, entscheidet nicht allein: Am Wettbewerb oder an der Disziplin stellst du unter **Ergebnisse vom Gameserver** ein, ob es **Automatisch übernehmen** soll, **Beide Teams bestätigen es**, **Die Turnierleitung bestätigt es** oder nur vermerkt wird.
- Schweigt TMT2 bei einem laufenden Match, wird nichts abgebaut; die Session wird nur als ohne Lebenszeichen markiert.
- Der Match-Chat ([Community](community.md)) und der allgemeine Chat im Spiel werden gespiegelt; Team-Chat und Befehle bleiben draußen.

## Auf der Demo-Brand ausprobieren

- Der **Spielkatalog** der Demo-Brand enthält Counter-Strike 2 mit dem Modus competitive-5on5; unter **Game-Server** stehen **Demo-CS2 Server 1**, **Demo-CS2 Server 2** und **Demo-CS2 Server 3 (Reserve)** (ausgeschaltet). Rocket League und das Zeitrennen laufen als Turniere ohne automatische Server und kommen im Spielkatalog nicht vor.
- Bei **Demo-LAN Live** gibt es unter **Game-Sessions** drei Sessions zu echten Matches: eine läuft live auf **Demo-CS2 Server 1**, eine wartet auf ihr Spiel morgen, eine ist fehlgeschlagen und **Braucht die Turnierleitung**. Probiere dort **Erneut versuchen** und **Manuellen Server anhängen**.
- Die Demo-Brand hat bewusst keine Spawnpoint- oder TMT2-Verbindung, damit nichts versucht, echte Server zu mieten. Darum wird auf der Test-Instanz die laufende Session nach etwa zehn Minuten als ohne Lebenszeichen markiert (sie bleibt live), und die wartende scheitert, sobald ihr Termin kommt. Die Seite **GameOps-Verbindungen** siehst du nur als Betreiber-Admin.

## Weiterlesen

- [Wettbewerb (competition)](competition.md): Disziplinen, Spielplan, Ergebnisse
- [Community (community)](community.md): der Match-Chat
- [`docs/operations.md`](../../../operations.md): Anbindung von Spawnpoint und TMT2, für den Betrieb
- Für Entwickler:innen: [`app-modules/game-ops/SPEC.md`](../../../../app-modules/game-ops/SPEC.md)
- Warum so: [ADR-0012](../../../decisions/0012-gameops-orchestration.md) (GameOps-Orchestrierung)
