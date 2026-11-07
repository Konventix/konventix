# Konventix mit Claude verbinden

Mit dem MCP-Server von Konventix können KI-Anwendungen wie Claude (Claude Desktop, Claude Code, die Connectoren auf claude.ai) mit den Daten deiner Instanz arbeiten: Veranstaltungen, Anmeldearten, Kontingente, Gutscheine, Sitzpläne, Rechtstexte und mehr lesen und ändern. Die Anwendung handelt dabei **mit deinen Rechten**, nicht mit eigenen. Warum es so gebaut ist: [ADR-0096](../../decisions/0096-mcp-server-on-its-own-host-with-oauth-2-1.md).

**Ohne Vorarbeit des Betreibers geht nichts.** Der MCP-Server ist auf jeder Instanz **ausgeschaltet**, bis zwei Dinge geschehen sind:

1. Der Betrieb hat der Instanz einen **eigenen MCP-Host** gegeben (zum Beispiel `mcp.deine-instanz.example`). Der Host wird bei der Installation gesetzt (`konventix:install --mcp-host`, im Helm-Chart ein Wert) und steht nicht in der Konsole. Ohne Host gibt es keinen MCP-Server.
2. Ein Betreiber-Admin hat unter **Betreibereinstellungen** den Schalter **MCP-Server aktiviert** eingeschaltet. Ausgeschaltet antwortet der Host jeder Anfrage mit einer Fehlermeldung, und bereits ausgestellte Freigaben ruhen, bis der Schalter wieder an ist.

- [Für alle, die verbinden](#für-alle-die-verbinden): verbinden, zustimmen, trennen
- [Was die Anwendung darf](#was-die-anwendung-darf)
- [Für Betreiber](#für-betreiber): einschalten, Clients sperren

## Für alle, die verbinden

Du brauchst ein Konto bei der Instanz mit mindestens einer Rolle. Wer keine Rolle hat, bekommt auf der Zustimmungsseite eine Absage: Es gäbe nichts, womit die Anwendung handeln könnte.

### Verbinden

Die Adresse des Servers ist `https://<MCP-Host>/mcp`. Du trägst sie einmal ein, alles Weitere (Registrierung, Anmeldung, Zustimmung) läuft automatisch.

- **Claude Desktop und claude.ai:** Öffne die Einstellungen für Connectoren, wähle **Benutzerdefinierten Connector hinzufügen** und trage die Adresse ein. Claude öffnet danach ein Browserfenster zur Zustimmung.
- **Claude Code:** `claude mcp add --transport http konventix https://<MCP-Host>/mcp`, danach in Claude Code `/mcp` und **Konventix** wählen, um dich anzumelden.

### Zustimmen

Im Browser meldest du dich ganz normal an, auf der Konsolenadresse deiner Instanz, mit allem, was dort auch sonst geht (Passwort, Passkey, Single Sign-On). Dann siehst du die Zustimmungsseite **Anwendung verbinden**:

- den **Namen** der Anwendung. Den hat die Anwendung selbst gewählt; prüfe ihn nicht allein, sondern sieh dir auch an,
- **Danach geht es zurück zu**: die Adresse, zu der dich der Browser nach der Zustimmung schickt. Bei Claude auf dem eigenen Rechner steht dort `127.0.0.1` oder `localhost` mit dem Hinweis „eine Anwendung auf diesem Computer“, bei claude.ai `claude.ai`;
- als wen du angemeldet bist, und den Hinweis, dass die Anwendung **mit deinen Rechten** handelt: Sie kann alles lesen und ändern, was du kannst, in jeder Marke, in der du eine Rolle hast, bis du sie trennst.

Stimme nur Anwendungen zu, die du selbst gerade gestartet hast. **Zustimmen** schließt die Verbindung ab, **Abbrechen** verweigert sie. Die Seite erscheint bei jeder neuen Verbindung, auch wenn du die Anwendung schon einmal verbunden hattest.

### Trennen

Unter **Erweiterungen › Verbundene Anwendungen** siehst du alle Anwendungen, die du freigegeben hast, mit Verbindungsdatum und letzter Nutzung. **Trennen** beendet die Freigabe sofort: Der nächste Aufruf der Anwendung scheitert. Willst du sie wieder nutzen, verbindest du neu und stimmst neu zu.

Die Freigabe endet außerdem von selbst, wenn du die Anwendung zwei Wochen nicht benutzt (Refresh-Token) oder 90 Tage nach deiner Freigabe, egal wie oft sie benutzt wurde; und sofort, wenn dein Konto gesperrt, gelöscht oder mit einem anderen zusammengeführt wird oder wenn du dein Passwort änderst oder zurücksetzt oder deine anderen Sitzungen abmeldest.

## Was die Anwendung darf

- **Genau deine Rechte, bei jedem Aufruf neu geprüft.** Nimmt dir jemand eine Rolle, wirkt das beim nächsten Aufruf. Was du nicht darfst, scheitert mit einer Fehlermeldung, und es wird nichts geschrieben.
- **Marken:** Die meisten Werkzeuge nehmen die Marke als Argument. Claude fragt mit `list_brands` zuerst, welche du sehen darfst. Eine Marke, in der du keine Rolle hast, existiert für die Anwendung nicht.
- **Nur die Werkzeuge, die du nutzen darfst, werden angezeigt.** Claude bekommt die Werkzeuge, die deine Rollen erlauben; wer nur eine schmale Rolle hat, sieht eine kurze Liste. Die Liste wird bei jedem Abruf neu gelesen, eine entzogene Rolle fehlt also schon in der nächsten Liste. Ein Werkzeug eines Moduls, das für jede Marke, in der du arbeiten darfst, abgeschaltet ist, wird ebenfalls nicht angezeigt. Die Liste ist eine Erleichterung: Jeder Aufruf wird weiterhin geprüft, und ein nicht angezeigtes Werkzeug verweigert dich auch, wenn es direkt aufgerufen wird.
- **Alles, was die Token-API (`/v1`) kann,** lesend und schreibend, mit denselben Prüfungen: Veranstaltungen, Veranstaltungsorte, Anmeldearten, Kontingente, Gutscheine, Rechtstexte, FAQ, Sitzpläne, Importe, die Seiteneinstellungen einer Marke, das Programm einer Veranstaltung (Tracks, Orte, Wettbewerbs-Auswahl, Programmpunkte), Sponsoren mit ihrer Auswahl für Veranstaltungen und Wettbewerbe (Logos werden aus der Medienliste der Marke gewählt; Claude kann keine Datei hochladen, die Token-API schon) und die Crew-Planung des Dienstplans (Teams, Schichten, wer auf welcher Schicht ist, Zuweisen, Bestätigen, Ablehnen und Austragen; nicht das Übernehmen und Zurückgeben einer Schicht, das sind Aktionen der Helfer selbst) und die Planung der Wettbewerbe (Disziplinen, Wettbewerbe, Veröffentlichen, Absagen, Preise, Stufen mit ihren Plänen, Pausen des Boards, Anmeldung schließen und wieder öffnen, Starten; nicht der Turnier-Schreibtisch), die Einträge von News und Ankündigungen (Veröffentlichen verschickt keine Mail, solange der Aufruf nicht `notify: true` setzt) und, nur lesend, Messaging (Versandprotokoll ohne Mailtext, Sperrliste, Vorlagenschlüssel und Mailkontingent). Was `/v1` nicht kann, kann auch Claude nicht.
- **Probelauf:** Wo die API es kennt, nimmt das Werkzeug `dryRun: true`. Es zeigt dann, was passieren würde, und speichert nichts. Schreibende Werkzeuge nehmen außerdem einen `idempotencyKey`, damit ein wiederholter Aufruf nicht doppelt wirkt.
- **Protokoll:** Jeder schreibende Aufruf steht im Prüfprotokoll, mit dir als Person und der Anwendung daneben. Lesen wird nicht protokolliert, außer wenn es Personen liefert (die Importlisten, der Dienstplan mit den Eingetragenen, die Mitgliedersuche, das Versandprotokoll und die Sperrliste): dann steht der Aufruf mit dir und der Anwendung im Protokoll, nicht die Daten. Ein Zugangsschlüssel oder Inhalte stehen dort nie.
- **Grenzen:** Pro Person und Anwendung sind 120 Aufrufe pro Minute möglich. Zugangsschlüssel (Access-Token) leben 30 Minuten und werden automatisch erneuert.

Ob Claude einen Schreibaufruf vorher bei dir erfragt, entscheidet Claude je Werkzeug anhand der Hinweise, die Konventix mitgibt (nur lesend, ändert Bestehendes, wiederholbar). Verlass dich nicht darauf: Gib Anwendungen nur Rechte, die du ihnen auch ohne Rückfrage zutraust. Wer weniger riskieren will, verbindet sich mit einem Konto, das nur die nötigen Rollen hat.

## Für Betreiber

### Einschalten

1. Lass vom Betrieb den MCP-Host setzen (siehe oben) und die Schlüssel für die Zugangsschlüssel bereitstellen.
2. **Betreibereinstellungen**, Schalter **MCP-Server aktiviert**. Der Hinweis darunter nennt den Host, oder sagt, dass keiner eingerichtet ist.
3. Das Ein- und Ausschalten steht im Prüfprotokoll. Ausschalten beendet **keine** Verbindung; um alle sofort zu beenden, nutze **Alle MCP-Verbindungen widerrufen** neben dem Schalter (ebenfalls im Prüfprotokoll). Danach gibt jede Person erneut frei.

### Clients sehen und sperren

Unter **Erweiterungen › MCP-Clients** (Berechtigung `extensibility.manage-mcp-clients`, nur Betreiber-Admins) stehen alle Anwendungen, denen jemand zugestimmt hat, mit der Zahl der Personen und der letzten Nutzung. **Sperren** beendet sofort jede Freigabe für diesen Client, bei allen Personen; der nächste Aufruf scheitert. Gesperrte Clients können sich nicht mehr melden. Eine Anwendung kann sich neu registrieren, jede Person muss dann neu zustimmen.

Wer sich selbst oder eine Anwendung nicht kennt, sperrt im Zweifel: Sperren ist folgenlos, solange niemand etwas anderes damit verbunden hatte.

### Datenschutz

Verbundene Anwendungen, Zustimmungen und Zeiten stehen im Datenexport der Person. Wird ihr Konto gelöscht, werden ihre Freigaben und Token gelöscht.
