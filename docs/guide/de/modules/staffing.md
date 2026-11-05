# Personalplanung (staffing)

Personalplanung ist für die Leute, die eine Veranstaltung betreiben statt besuchen: Teams, Schichten und wer sie übernimmt. Die Leitung legt den Dienstplan an und füllt Lücken, Helfende tragen sich selbst ein oder geben eine Schicht zurück. Wer eine Schicht bekommt, erhält automatisch ein Crew-Badge für den Einlass.

**Pro Brand zuschaltbar** (Modul-Schalter, siehe [Eine Brand einrichten](../03-brand-einrichten.md#module)). Ist das Modul aus, gibt es keine Teams, keinen Dienstplan und keinen Crew-Abschnitt; Anmeldung und Einlass laufen weiter.

## Wer damit arbeitet

- **Staffing Lead** plant Teams und Schichten und vergibt Plätze an andere. **Helper** sieht den Dienstplan, übernimmt Schichten und gibt sie zurück. **Brand Admin** darf alles ([Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)).
- Beide Rollen arbeiten in der Konsole und sehen dort nur, was ihre Rolle erlaubt. Besucher:innen sehen höchstens den öffentlichen Crew-Abschnitt.

## Wo du es findest

- Konsole: **Personalplanung › Personalplanung** wählt die Veranstaltung. Auf der Übersichtsseite der Veranstaltung öffnet der Knopf **Personalplanung** ihren Dienstplan; dort führt **Teams** zur Teamliste.
- Öffentlich: auf der Veranstaltungsseite der Abschnitt **Unsere Crew**.

## Wichtige Begriffe

- **Team**: ein Arbeitsbereich (z. B. Einlass, Bar) mit **Bereich** als Etikett. Teams hängen an einer Veranstaltung.
- **Schicht**: ein Zeitraum für ein Team. Sie bleibt **Entwurf**, bis du sie veröffentlichst, und ist erst danach buchbar. Eine Schicht hat eine oder mehrere **Rollen** mit **Personen** als Soll.
- **Badge-Rolle**: die Rolle, die auf dem Crew-Badge der Person steht.
- **Anfrage**: Bei Teams mit Bestätigung fragen Helfende einen Platz nur an (**Angefragt**), eine Teamleitung entscheidet.
- **Lücke**: Selbst mit allen offenen Anfragen sind es weniger Leute als das Soll. Sonst steht an der Schicht **Anfragen offen** (erst mit den Bestätigungen reicht es) oder **Voll besetzt**.

## Typische Aufgaben

1. **Dienstplan aufsetzen:** Öffne **Teams** und lege mit **Neues Team** ein Team an (Name, Bereich; **Anmeldungen brauchen die Bestätigung einer Teamleitung**, wenn Helfende nur anfragen sollen). Im Dienstplan legt **Neue Schicht** Team, Titel, Tag, **Beginn**, **Ende** und Rollen fest. Die Schicht bleibt Entwurf, bis du **Veröffentlichen** klickst.
2. **Schicht übernehmen:** Im Dienstplan zeigt **Meine** deine Schichten. Bei einem freien Platz (**Offen**) klickst du **Übernehmen**, bei einem Team mit Bestätigung **Anfrage**. Mit **Zurückgeben** (oder **Anfrage zurückziehen**) gibst du die Schicht wieder ab.
3. **Lücken füllen:** Der Filter **Nur Lücken** zeigt, wo Leute fehlen. **Zuweisen** sucht Mitglieder der Brand nach Name, Handle oder E-Mail. Anfragen entscheidest du mit **Bestätigen** oder **Ablehnen**, und eine Person nimmst du mit **Austragen** wieder von der Schicht. Die Darstellung **Verlauf** zeigt die Schichten auf der Zeitachse; ziehst du eine Schicht, verschiebst du sie.

## Gut zu wissen

- Eintragen geht nur in veröffentlichte, nicht stornierte Schichten, nur solange Platz ist, und nur einmal pro Schicht und Person.
- Mit jeder bestätigten Schicht stellt Konventix ein Crew-Badge aus. Gibt die Person die Schicht zurück, trägt eine Teamleitung sie aus oder wird die Schicht abgesagt, verfällt das Badge dieser Schicht.
- **Schicht absagen** trägt alle Eingetragenen aus.
- Zeiten gelten in der Zeitzone der Veranstaltung; ein Ende vor dem Beginn liegt am nächsten Morgen.
- Ein Team lässt sich nur löschen, wenn es keine Schichten mehr hat.
- Der Crew-Abschnitt nennt nur Leute mit bestätigter Schicht in einer veröffentlichten Schicht, die einen Benutzernamen haben und im Profil **Zeig mich als Teilnehmer:in auf den Veranstaltungsseiten, für die ich angemeldet bin** angehakt haben. Pro Team stehen höchstens zwölf Personen da, der Rest wird gezählt; wer gerade Dienst hat, ist markiert (**Gerade im Dienst**).

## Planen per Skript oder mit Claude

Die Token-API (`/v1`) und die Claude-Verbindung können die Crew planen: Teams auflisten, anlegen, ändern und löschen; Schichten auflisten, anlegen, ändern, veröffentlichen und absagen; auflisten, wer auf welcher Schicht ist; Mitglieder suchen, die zugewiesen werden können; zuweisen, bestätigen, ablehnen und austragen. Dafür braucht es nur die Rollen des Dienstplans: Zum Lesen das Recht `staffing.view-roster`, zum Schreiben `staffing.manage-teams`, `staffing.manage-shifts`, `staffing.manage-shift-roles` und `staffing.manage-assignments`, genau wie in der Konsole. Eine Schicht übernehmen und zurückgeben sind Aktionen der Helfer selbst und gibt es hier nicht.

- Jeder Aufruf tut, was der Knopf in der Konsole tut, nicht mehr: Zuweisen oder Bestätigen stellt das Crew-Badge aus, Austragen oder Absagen zieht es zurück. **Weder die Konsole noch die API schicken der Person eine Mail oder Nachricht.**
- Jeder schreibende Aufruf steht im Prüfprotokoll, mit dem Token oder der Person als Handelnden. Mit `dryRun` wird ein Schreibzugriff probiert und zurückgerollt: nichts wird gespeichert, kein Badge ausgestellt, kein Protokolleintrag geschrieben.
- Eine Schichtänderung nennt die Version, die gelesen wurde; hat jemand die Schicht inzwischen geändert, wird sie abgelehnt (409) und die Schicht muss neu gelesen werden.
- Dienstplan und Mitgliedersuche liefern Personen: Kennung, Name und Handle, nie eine E-Mail-Adresse (die Adresse wird nur durchsucht). Über Claude stehen diese beiden Lesezugriffe im Prüfprotokoll.

## Auf der Demo-Brand ausprobieren

- Melde dich als **Clara Demo** (Rolle **Helper**) an und öffne **Personalplanung**. Bei **Demo-LAN Live** läuft zum Zeitpunkt des Einspielens eine Schicht von ihr am Infopoint; bei **Demo-LAN Vorverkauf** hat sie eine Schicht übernommen und eine zurückgegeben. Auch Hanna hat bei **Demo-LAN Live** eine angenommene Schicht im Team Einlass.
- Als Brand Admin siehst du bei **Demo-LAN Vorverkauf** in den Teams **Einlass**, **Bar**, **Technik**, **Turnierleitung** und **Auf- und Abbau** freie, gefüllte, eine abgesagte und eine unveröffentlichte Schicht. Probiere **Nur Lücken**, **Zuweisen** und die Darstellung **Verlauf**.
- **Demo-LAN Rückblick** zeigt den Dienstplan nach der Veranstaltung, **Demo-LAN Planung** nur angelegte Teams ohne Schichten; **Demo-LAN Ankündigung** hat noch keine Personalplanung.
- Der Abschnitt **Unsere Crew** steht auf den Veranstaltungsseiten von Anfang an: Clara und rund zwei Drittel der Mitglieder haben die Auflistung im Profil angehakt. Nimm den Haken als **Clara Demo** heraus und lade die Veranstaltungsseite neu, um zu sehen, wie sie verschwindet.

## Weiterlesen

- [Einlass (admission)](admission.md): das Crew-Badge als Zugang
- [Agenda (agenda)](agenda.md): das öffentliche Programm; eine Schicht ist kein Programmpunkt
- [Eine Brand einrichten](../03-brand-einrichten.md#module) und [Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)
- Für Entwickler:innen: [`app-modules/staffing/SPEC.md`](../../../../app-modules/staffing/SPEC.md)
