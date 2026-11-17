# Wettbewerb (competition)

Wettbewerb ist das Turniermodul. Du legst fest, worin gespielt wird, öffnest die Anmeldung, losst den Turnierbaum aus, trägst Ergebnisse ein und zeigst Platzierungen und Preise öffentlich. Mitspielen kann, wer ein Ticket auf den eigenen Namen hat.

**Pro Brand zuschaltbar** (Modul-Schalter, siehe [Eine Brand einrichten](../03-brand-einrichten.md#module)). Ist das Modul aus, gibt es keine Turniere, und die Spielserver-Automatik ([Spielbetrieb](game-ops.md)) tut ebenfalls nichts.

## Wer damit arbeitet

- **Tournament Admin** darf alles außer Ergebnisse nachträglich zu korrigieren; das bleibt **Brand Admin** (oder einer Rolle, der du es gibst). **Tournament Desk** checkt Teams ein, setzt Spiele an und trägt Ergebnisse ein ([Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)).
- Spielende melden Teams an, treten mit einem Einladungscode bei, checken ein und melden Ergebnisse. Gäste lesen die Turnierseiten.

## Wo du es findest

- Konsole: **Wettbewerb › Wettbewerbe**, **Wettbewerb › Turnierboard**, **Wettbewerb › Disziplinen**. Am Wettbewerb öffnet **Turnierleitung** den Desk. Die **Nachfrage-Übersicht** steht im Kopf der Liste, sobald eine Veranstaltung gewählt ist.
- Öffentlich: die Turnierübersicht der Veranstaltung (`/events/<slug>/tournaments`) und eine Seite je Wettbewerb. Spielende finden ihre Teams unter **Meine Turniere**, erreichbar über die Karten im Live-Hub und die Links in den Mails.

## Wichtige Begriffe

- **Disziplin**: worin gespielt wird (Videospiel, Tabletop, Quiz, Jurywertung), mit **Teamgröße**, **Durchschnittliche Spielminuten** und **Unentschieden sind möglich** als Voreinstellung für jeden Wettbewerb darin.
- **Wettbewerb**: ein Turnier einer Veranstaltung mit Anmeldefenster, Teilnahmelimit und Status.
- **Runde** (im Editor teils **Stages**): hat einen **Modus**, etwa **K.-o.-System**, **Jeder gegen jeden**, **Gruppenphase** oder **Bestenliste**.
- **Setzliste**: die Reihenfolge, nach der ausgelost wird.
- **Streitfall**: zwei Teams melden Verschiedenes; die Turnierleitung entscheidet.

## Typische Aufgaben

1. **Wettbewerb aufsetzen:** Lege unter **Disziplinen** eine Disziplin an, dann **Neuer Wettbewerb** (Veranstaltung, Disziplin, **Anmeldung öffnet**, **Anmeldung schließt**, **Teilnahmelimit**, erste Runde). Er beginnt als **Entwurf**. In der Karte **Status** machst du ihn mit **Veröffentlichen** sichtbar; im eingestellten Fenster ist dann die Anmeldung offen. **Preise** (mit **Gestiftet von**) pflegst du im selben Editor.
2. **Anmeldung betreuen und starten:** Auf dem Desk führt **Teilnehmende und Teams** zur Teamliste. Unvollständige Teams füllst du mit **Auffüllen** aus der Interessentenliste oder lehnst sie mit **Ablehnen** ab. Nach **Anmeldung schließen** (oder automatisch zum Anmeldeschluss) speicherst du die **Setzliste** mit **Reihenfolge speichern**, klickst **Turnierbaum erzeugen** und dann am Wettbewerb **Starten**. Der Start verlangt einen ausgelosten Baum und keine unvollständigen Teams.
3. **Jemanden von Hand eintragen:** Wer an der Anmeldung nicht selbst klickt, trägst du auf der Seite **Teilnehmende und Teams** unter **Eintrag anlegen** ein (Berechtigung `competition.manage-entrants`). Suche die Person (Name oder Benutzername) und klicke **Eintrag hinzufügen**. Bei Einzelturnieren entsteht ein Team aus einer Person; lässt du den Namen leer, heißt es wie ihr Handle. Bei Teamturnieren tippst du den Teamnamen ein, die Person wird Captain und das Team bleibt unvollständig, bis die übrigen Spielenden mit dem Einladungscode beitreten oder du sie über **Spieler:in hinzufügen** ergänzt. Die Person bekommt eine Mail, damit niemand ohne sein Wissen im Turnier steht. Es gelten dieselben Regeln wie bei der Selbstanmeldung (Ticket auf den eigenen Namen, ein Team pro Wettbewerb, verknüpftes Konto, Teilnahmelimit); eine Absage nennt den Grund. Das geht auch nach Anmeldeschluss, solange der Wettbewerb veröffentlicht oder die Anmeldung geschlossen ist und noch kein Turnierbaum ausgelost wurde.
4. **Spieltag:** Auf dem Desk setzt du Spiele an (**Zeit setzen**, **Runde ansetzen**), startest sie und trägst Ergebnisse ein (**Eintragen**). Melden die Teams selbst, bestätigt die Gegenseite; bei Widerspruch entsteht ein Streitfall, den du mit Begründung entscheidest. **Beenden** macht die Platzierungen endgültig.
5. **Zeitplan im Blick:** Das **Turnierboard** legt alle Wettbewerbe einer Veranstaltung auf eine Zeitachse, mit **Pausen** und dem **Aufruf zum Spielen**, der Spielende zu ihrem Match ruft.

**Spätere Stages bearbeiten.** Solange eine spätere Stage noch nicht begonnen hat, steht in ihrer Zeile unter **Stages** der Knopf **Stage bearbeiten**. Er öffnet in dieser Zeile dieselben Felder wie beim Anlegen, mit den Werten der Stage vorbelegt: Name, Modus, Teilnehmerfeld, **Wie viele kommen weiter** und die Einstellungen des Modus. **Speichern** übernimmt die Änderung, **Abbrechen** verwirft sie. Es gelten dieselben Prüfungen wie beim Anlegen. Wie viele weiterkommen, wird bei der Stage davor gespeichert und beim Auslosen dieser Stage angewendet; deshalb lässt es sich auch ändern, wenn die Stage davor schon ausgelost oder beendet ist. Begonnen hat eine Stage, sobald sie ausgelost ist oder Spiele, Ergebnisse oder Zeiten hat; dann gibt es keinen Knopf mehr, und die Änderung wird auch auf anderem Weg abgelehnt. Die erste Stage änderst du weiter in der Karte **Erste Runde**. Ändert sich der Modus, übernimmt der Zeitplan der Stage die Standarddauern des neuen Modus, sofern du sie nicht selbst angepasst hast; das voraussichtliche Ende im öffentlichen Programm zieht nach. Die Änderung steht im Prüfprotokoll.

## Teams vor dem Start

- **Unvollständige Teams** stehen im Desk im Abschnitt **Unvollständige Teams** (unter **Teilnehmende und Teams**). Jedes hält einen Platz. Du füllst es mit **Auffüllen** aus der Interessentenliste oder lehnst es mit **Ablehnen** ab, dann wird der Platz frei. Solange eines übrig ist, startet der Wettbewerb nicht. Es gibt dafür bewusst keine Option „trotzdem starten“.
- **Ein Team je Teamgröße (ab 0.45.0).** Ein Team, das noch in einem Wettbewerb mit anderer Teamgröße spielt (zum Beispiel ein laufendes 1v1), kann sich nicht für ein 2v2 anmelden. Die Anmeldung wird abgelehnt und nennt den Wettbewerb; der Link **Neues Team für dieses Turnier anlegen** führt zum Formular **Neues Team gründen**. Meldest du in der Konsole jemanden an, entsteht immer ein neues Team; dort kommt der Fall nicht vor.
- **Beendete Turniere binden nicht mehr (ab 0.45.0).** Ein Wettbewerb, der **beendet** oder **abgesagt** ist, hält ein Team nicht mehr fest. Ein Team aus einem abgeschlossenen 1v1 kann also in ein 2v2 wachsen, per Einladungscode ebenso wie durch dich in der Konsole. Läuft das 1v1 noch, bleibt es bei der Ablehnung.

## Ein Match spielen

Aus Sicht der Spielenden. Das Beispiel ist ein CS2-Match; wo es bei anderen Spielen anders läuft, steht es dabei.

1. **Steam verknüpfen, vor der Anmeldung.** Ohne verknüpftes Steam-Konto gibt es kein CS2-Match: Der Server braucht deine Steam-ID. Die Turnierseite sagt es im Kasten **Spielen** („Für dieses Turnier brauchen alle im Team ein verknüpftes Steam-Konto“) und bietet **Steam-Konto verknüpfen** an. Das führt zu **Verknüpfte Konten** in deinen Einstellungen. Das gilt für alle im Team; fehlt bei einer Person das Konto, wartet das Match auf die Turnierleitung ([Spielbetrieb](game-ops.md)).
2. **Dein nächstes Spiel finden.** Im Live-Hub zeigt die Karte **Nächste Spiele** deine Matches mit Zeit, Gegner und Chat. Alle deine Teams stehen unter **Meine Turniere**. Ein Klick auf das Match öffnet die Match-Seite.
3. **Zum Server verbinden.** Sobald der Server bereit ist, erscheint in der Karte und auf der Match-Seite der Abschnitt **Gameserver**, und zwar nur für die Spielenden dieses Matches. Er zeigt den Befehl `connect Adresse:Port; password …`. Du hast zwei Wege: **In Steam beitreten** startet CS2 direkt, oder du kopierst den Befehl mit dem Kopieren-Knopf (**Connect-Befehl kopieren**) und fügst ihn in die CS2-Konsole ein. Solange kein Server läuft, fehlt der Abschnitt. Ob und wann ein Server kommt, entscheidet [Spielbetrieb](game-ops.md); lauf nicht zu früh los, der Server wird erst kurz vor dem Spiel geholt.
4. **Spiele ohne Servergesteuerung.** Bei einem Spiel mit der Engine **Ohne Server-Steuerung** (zum Beispiel ein Minecraft-Turnier) gibt es keinen Server pro Match und keinen **Gameserver**-Abschnitt. Ihr spielt, wo die Turnierleitung es angesagt hat, und das Ergebnis wird von Hand gemeldet (Schritt 6).
5. **Chat.** Die Match-Seite hat einen Chat für das Match. Bei CS2 wird der allgemeine Chat im Spiel mit dem Match-Chat gespiegelt; die Seite sagt dann **Wird auch auf dem Gameserver angezeigt**. Team-Chat und Befehle bleiben draußen.
6. **Ergebnis melden.** Unter **Euer Ergebnis** trägst du die Punkte beider Seiten ein und klickst **Ergebnis melden**. Wer melden darf, stellt die Turnierleitung pro Wettbewerb ein; steht dort „Bei diesem Turnier trägt die Turnierleitung die Ergebnisse ein“, meldest du dich nach dem Spiel bei der Turnierleitung. Meldet ein Team, sieht die Gegenseite „Der Gegner meldet: …“ und klickt **Ergebnis bestätigen**; erst dann zählt es. Meldet der Gameserver selbst, steht das dort, mit **Gameserver-Ergebnis bestätigen**; wie viel davon ohne euch zählt, stellt die Turnierleitung ein.
7. **Streit.** Stimmt ein Ergebnis nicht, klickst du **Ergebnis anfechten** und schreibst kurz, was nicht stimmt. Das Match steht dann als **Streitfall offen**. Die Turnierleitung sieht beide Meldungen und entscheidet mit Begründung; die steht im Verlauf der Match-Seite. Gibst du dem Gegner doch recht, löst **Ergebnis bestätigen** den Streit auf.

**Die Turnierleitung entscheidet einen Streitfall** auf dem Desk unter **Offene Streitfälle**: Dort stehen beide Meldungen nebeneinander (mit Beweisbild, falls eines hochgeladen wurde). **Streitfall entscheiden** öffnet den Dialog; du trägst das Ergebnis und eine **Notiz** ein, die beide Seiten lesen.

## Grand Prix: Rennen mit mehreren Fahrern

Für Renn- und Partyspiele wie Mario Kart, Go-Kart oder F1 wählst du als **Modus** der Runde **Grand Prix**. Alle Fahrer einer Runde fahren mehrere Rennen in Lobbys zu je n Fahrern; die Platzierungen werden über eine Punktetabelle gewertet und zu einer Tabelle summiert. Von Runde zu Runde wird das Feld kleiner (zum Beispiel 24 → 12 → 4), bis das Finale den Sieger ermittelt.

**Runde einrichten.** Die erste Runde stellst du in der Karte **Erste Runde** oben im Wettbewerb ein; sie wird mit der Seite gespeichert. Weitere Stages legst du unter **Stages** mit **Weitere Stage hinzufügen** an: Das öffnet ein kleines Formular, das eine Stage nach der letzten anlegt und die Stages darüber nicht ändert; **Stage hinzufügen** speichert sie. Beim Anlegen des Wettbewerbs (erste Runde) oder in diesem Formular wählst du den Modus **Grand Prix** und stellst ein:

- **Fahrer pro Rennen** (2 bis 16) und **Rennen pro Runde**, bei Punkten je Grand Prix die Zahl der **Grand-Prix-Cups**. Passt das Feld nicht glatt in die Lobbys, fahren die Lobbys mit höchstens n Fahrern, die Größen unterscheiden sich um höchstens eins.
- **Ein Ergebnis wird gemeldet als**: **Platzierung je Rennen** (die Zieleinlaufreihenfolge, die Punkte kommen aus der Tabelle) oder **Punkte je Grand Prix** (die Summe eines Cups je Fahrer, wie auf dem Ergebnisbildschirm von Mario Kart).
- **Lobbys**: **Feste Gruppen** (bei der Auslosung gebildet, alle Rennen der Runde in derselben Lobby) oder **Neu gemischt je Rennen**. **Wer zusammen fährt**: **Nach Setzung (Snake)** oder **Zufällig**, bei neu gemischten Runden auch **Nach aktuellem Tabellenstand**, damit Gleichstarke zusammen fahren. Die Lobbys eines neu gemischten Rennens entstehen, sobald das vorige Rennen vollständig gemeldet ist.
- **Punktetabelle**: **Linear**, **Mario Kart 8** (15, 12, 10 … 1), **Formel 1** (25, 18, 15 …) oder **Eigene**. Plätze hinter der Liste und Fahrer, die nicht ins Ziel kamen, bekommen 0 Punkte.
- **Weiterkommende je Lobby** und **Auffüller aus den Besten des Rests**: Die besten k jeder Lobby kommen weiter, dazu die besten des Rests, damit die nächste Runde volle Lobbys hat. Bei neu gemischten Lobbys zählt die Gesamttabelle.

Nach der Auslosung sind Lobbygröße, Rennen, Ergebniseinheit und Lobbymodus eingefroren; Punktetabelle und Weiterkommen kannst du noch ändern, die Tabelle wird neu berechnet.

**Am Spieltag.** Auf dem Desk steht jedes Rennen als **Lobby A, B …**. Ein Fahrer der Lobby oder du meldest die Platzierung aller Fahrer (Platz 1 bis n ohne Lücke und ohne Doppelung; ein leerer Platz heißt „nicht im Ziel“) beziehungsweise die Punkte aller Fahrer. Die anderen der Lobby bestätigen mit **Ergebnis bestätigen** oder melden etwas anderes, dann entscheidet der Desk wie bei jedem Streitfall. Wer ausscheidet oder disqualifiziert wird, verlässt die Lobby; bleibt nur einer übrig, gewinnt er das Rennen.

**Die Tabelle** sortiert nach Punkten, dann nach Siegen, dann nach den Platzierungen (mehr zweite, dann dritte Plätze …), dann nach dem Ergebnis im letzten Rennen. Ist danach noch nichts entschieden, steht beides auf demselben Platz und die Tabelle markiert **Gleichstand an der Grenze**, sobald die Grenze zur nächsten Runde durch die Gleichen läuft. Konventix entscheidet das nie nach einer ID: Du bringst die Fahrer unter der Tabelle mit **Nach oben** und **Nach unten** in die Reihenfolge, die ihr entscheidet, und speicherst sie mit **Diese Reihenfolge festlegen**. Bis dahin lässt sich die nächste Runde nicht auslosen.

**Öffentlich** sehen alle die Rennen mit Einlauf und Punkten, die Gesamttabelle, die Tabelle je Lobby und die Markierungen **Kommt weiter** und **Kommt weiter (Auffüller)**. Hat der Wettbewerb mehrere Runden, zeigt die Seite die laufende (die zuletzt gestartete) und oben eine Leiste, mit der Besucher zu früheren und späteren Runden wechseln; das gilt für jeden Modus.

## Gut zu wissen

- Solange jemand in einem Team angemeldet ist, ist sein Ticket gesperrt und lässt sich nicht umschreiben. Verliert die Person das Ticket, scheidet sie aus dem Team aus.
- Es gibt keine Warteliste: Ist das Feld voll, ist es voll. Nach dem Anmeldeschluss fügt nur noch die Turnierleitung Leute hinzu. Eine Person kann pro Wettbewerb nur in einem Team stehen.
- Unter **Check-in** wählst du **Kein Check-in**, **Selbst-Check-in** oder **Am Desk**. Optional müssen alle im Team vorher durch den Einlass.
- **Wer meldet** stellst du pro Wettbewerb ein (**Nur der Desk** oder **Die Teilnehmenden**); der Desk darf immer eintragen. Korrigieren braucht eine eigene Berechtigung und zieht Folgespiele nach sich.
- Preise sind reine Anzeige: Konventix hält nicht fest, wer einen Preis bekommen hat.
- **Schweizer System** ist wählbar, erzeugt aber nur die erste Runde; spätere Runden paart die Oberfläche noch nicht. Plane damit keinen echten Turniertag.
- **Wettbewerb absagen** lässt die Seite online, als abgesagt markiert, und lässt sich nicht zurücknehmen.

## Planen per Skript oder mit Claude

Die Token-API (`/v1`) und die Claude-Verbindung können Wettbewerbe planen: Disziplinen auflisten, anlegen und ändern; Wettbewerbe auflisten, lesen, anlegen und ändern (Einstellungen und erste Stufe); veröffentlichen, zurück in den Entwurf nehmen und absagen; Preise lesen und ersetzen; Stufen hinzufügen und entfernen, den Plan einer Stufe ersetzen sowie Pausen des Boards eintragen, ändern und löschen; die Anmeldung schließen, wieder öffnen und einen Wettbewerb starten. Gebraucht werden dieselben Competition-Rollen wie in der Konsole: `competition.view-competitions` zum Lesen, `competition.manage-competitions` für Wettbewerbe, Stufen und die genannten Schritte, `competition.manage-schedule` für Pläne und Pausen, `competition.manage-disciplines` für Disziplinen (Auflisten geht auch mit `competition.manage-competitions`, damit sich ein Wettbewerb ohne sie anlegen lässt). Der Turnier-Schreibtisch (Ergebnisse, Turnierbäume, Call to play), Teilnehmende, Check-in und das Beenden eines Wettbewerbs gehören nicht dazu.

- **Veröffentlichen** bringt die Seite auf die öffentlichen Seiten und ins Programm; **Absagen** ist endgültig und geht auch bei einem laufenden Wettbewerb: Die Seite bleibt als abgesagt markiert, das Programm streicht ihn, der Chat-Raum schließt, die Ticket-Sperren der Spielenden enden und angekündigte Matches werden abgesagt. Die Anmeldungen bleiben erhalten. **Keiner der beiden Aufrufe verschickt Mails.**
- **Anmeldung schließen** und **Starten** verschicken keine Mails und melden niemanden ab (unvollständige Teams warten auf dich). **Anmeldung wieder öffnen** kann Mails auslösen: Liegt der Anmeldeschluss weniger als 24 Stunden entfernt und wurde die Erinnerung „Anmeldung schließt bald“ noch nie verschickt, bekommen die Kapitäne unvollständiger Teams und Interessierte ohne Team sie innerhalb einer Minute. Starten ist endgültig; Wieder öffnen wird bei einem ausgelosten Turnierbaum abgelehnt.
- Preise speichern ersetzt die ganze Liste: Preise, die nicht mitgeschickt werden, fallen weg. Ebenso beim Plan einer Stufe: Was nicht mitgeschickt wird, wird geleert.
- Nur die letzte Stufe kann entfernt werden, und nur solange sie nicht ausgelost ist; Anmeldungen und ausgeloste Turnierbäume bleiben von Stufen- und Planänderungen unberührt. Eine Pause aus dem Programm kann hier nicht geändert werden. Pläne und Pausen verschieben die Endzeit, die das öffentliche Programm zeigt.
- Jede Änderung steht im Prüfprotokoll; mit `dryRun` wird sie probiert und zurückgerollt, nichts wird gespeichert, angekündigt oder protokolliert.
- Ein Lesezugriff zeigt, wie viele Anmeldungen ein Wettbewerb hat, nie wer sich angemeldet hat.

## Auf der Demo-Brand ausprobieren

- **Demo-LAN Vorverkauf**: Die Voranmeldung zum **CS2 5on5 Cup** ist offen (nur mit Ticket), **David Demo** steht schon drin. **Rocket League 2on2** sammelt Interessierte (vormerken kann sich nur, wer ein Ticket hat), das **Zeitrennen** ist noch **Entwurf**. Es gibt Preise, einer ist von Hexatech gestiftet.
- **Demo-LAN Live**: Der **CS2 5on5 Cup** ist zur Hälfte gespielt: ein Viertelfinale läuft auf **Demo-CS2 Server 1**, das Halbfinale ist für morgen angesetzt, und ein Spiel wartet auf die Ergebnismeldung von David, Captain von **Team David**, weil die Gegenseite schon gemeldet hat. **Rocket League 2on2** läuft als Gruppenphase mit einem Streitfall und einem Aufruf zum Spielen, dazu gibt es die Bestenliste **Zeitrennen** und die **Mario Kart Grand-Prix-Meisterschaft** (Grand Prix mit 24 Fahrern in sechs Lobbys, Cup vier halb gespielt, ein Gleichstand in Lobby A, über den die Turnierleitung entscheidet) (sieben bestätigte Zeiten, zwei warten auf die Turnierleitung, ein Eintrag ohne Zeit). **Bens Clan** steht ebenfalls in den Teamlisten. Im **Turnierboard** siehst du zwei Nachtpausen und den **Aufruf zum Spielen**, auf dem Desk den Streitfall.
- **Demo-LAN Rückblick** zeigt beendete Wettbewerbe mit Platzierungen neben der Preisliste (die Preise sind nur eine Anzeige), **Demo-LAN Archiv** ein beendetes Turnier, **Demo-Turniertag (abgesagt)** einen abgesagten Wettbewerb.
- **Demo-LAN Ankündigung** hat den **CS2 5on5 Cup**, dessen Anmeldung acht Wochen vor der Veranstaltung öffnet; Interesse vormerken kann dort noch niemand, weil dafür ein Ticket nötig ist.

## Weiterlesen

- [Spielbetrieb (game-ops)](game-ops.md): Spielkatalog, Server und Sessions
- [Agenda (agenda)](agenda.md): Turniere im Programm und Pausen
- [Sponsoring (sponsoring)](sponsoring.md): Sponsoren bei Wettbewerb und Preisen
- [Community (community)](community.md): Chat zu Wettbewerb und Match
- Für Entwickler:innen: [`app-modules/competition/SPEC.md`](../../../../app-modules/competition/SPEC.md)
- Warum so: [ADR-0024](../../../decisions/0024-competition-disciplines.md) (Disziplinen), [ADR-0085](../../../decisions/0085-ticket-lock-and-ticket-holding.md) (Ticket-Sperre)
