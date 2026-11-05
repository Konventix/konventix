# Konventix-Handbuch für Betreiber und Admins

Dieses Handbuch führt dich von einer frisch installierten Konventix-Instanz
bis zu einer Brand, auf der die erste Veranstaltung angelegt werden kann. Für
Organisator:innen gibt es dazu eine kurze Einführung in jedes Modul und eine
Demo-Brand zum Üben.

1. [Grundbegriffe](01-grundbegriffe.md) — Betreiber, Brand, Veranstaltung; Admin-Konsole und Brand-Seiten
2. [Erster Start](02-erster-start.md) — Installation, erste Anmeldung, Betreibereinstellungen
3. [Eine Brand einrichten](03-brand-einrichten.md) — Hostnamen, Darstellung, Design, Module, Inhalte
4. [Mail](04-mail.md) — Versand, Absender, Kontingent, Testmail
5. [Zahlungen](05-zahlungen.md) — Stripe, weitere Anbieter, Überweisung und Abendkasse
6. [Rollen und Benutzer:innen](06-rollen-und-benutzer.md) — wer was darf
7. [Rechtstexte und Datenschutz](07-rechtstexte-und-datenschutz.md) — Richtlinien, Impressum, Datenanfragen
8. [Demo-Brand und Testumgebung](08-demo-brand-und-testumgebung.md) — Zugang, Veranstaltungen, Demo-Konten und Übungen auf der Test-Instanz
9. [Benachrichtigungen und Bereitschaft](09-benachrichtigungen-und-bereitschaft.md) — Ketten, Stufen, Gruppen, Quittieren, Bereitschaftsplan
10. [Badges am Einlass](10-badges-am-einlass.md) — Etikett, Verbinden, Etikettenstationen, Spuren, Nachdrucke, das vorgedruckte A6
11. [Konventix mit Claude verbinden](11-konventix-mit-claude-verbinden.md) — MCP-Server, Zustimmung, Trennen, Clients sperren

Zu jedem der 21 Module gibt es außerdem eine kurze Einführung: wofür es da ist,
wer damit arbeitet, wo du es findest und wie die Alltagsaufgaben gehen. Sie
beginnt bei den [Modulen im Überblick](modules/README.md).

## Checkliste: bereit für die erste Veranstaltung

- [ ] Du kannst dich auf dem Admin-Host unter `/admin` anmelden ([2](02-erster-start.md)).
- [ ] **Betreibereinstellungen** sind vollständig: rechtlicher Name, Anschrift, Steuerangaben ([2](02-erster-start.md#betreibereinstellungen)).
- [ ] Die Brand ist angelegt, ihr Hostname zeigt per DNS auf die Instanz und die Startseite lädt ([3](03-brand-einrichten.md)).
- [ ] Logo, Favicon und Design sind gesetzt; die benötigten Module sind aktiviert ([3](03-brand-einrichten.md#module)).
- [ ] Die Fußzeile enthält Links zu Impressum und Datenschutz ([3](03-brand-einrichten.md#fußzeile-seiten-und-menü)).
- [ ] Eine **Testmail an mich senden** ist angekommen ([4](04-mail.md)).
- [ ] Mindestens eine Zahlungsart ist verbunden, sofern etwas kostet ([5](05-zahlungen.md)).
- [ ] Die Platzhalter-Rechtstexte sind durch eure echten Texte ersetzt und veröffentlicht ([7](07-rechtstexte-und-datenschutz.md)).
- [ ] Das Team hat seine Rollen auf der Brand ([6](06-rollen-und-benutzer.md)).

Installation und Betrieb der Instanz selbst (Kubernetes, Datenbank, Backups,
Monitoring) beschreiben das Helm-Chart (`konventix-helm`, README) und
[`docs/operations.md`](../../operations.md).
