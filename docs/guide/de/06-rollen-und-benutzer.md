# Rollen und Benutzer:innen

## Wie Berechtigungen funktionieren

Wer in der Admin-Konsole was darf, regeln **Rollen**. Eine Rolle bündelt
Berechtigungen und gilt immer für einen Bereich:

- **Betreiberebene** — ab Werk eine Rolle, **Operator Admin**. Wer sie hat,
  darf alles, was die Konsole bietet, und sieht alle Brands.
- **Brand-Ebene** — Rollen gelten nur auf der Brand, auf der sie vergeben
  wurden. Wer auf Brand A „Shop Manager“ ist, hat auf Brand B keine Rechte,
  solange dort keine Rolle vergeben ist.

Brand-Nutzer:innen wählen in der Konsole oben die Brand aus, auf der sie
arbeiten. Was sie sehen, richtet sich nach ihren Rollen auf genau dieser
Brand.

### Was nur dem Betreiber vorbehalten ist

Manche Berechtigungen gibt es nur auf Betreiberebene. Sie lassen sich keiner
Brand-Rolle zuweisen, auch nicht **Brand Admin**; Seiten dafür sehen
Brand-Nutzer:innen gar nicht erst in der Konsole. Beim Betreiber bleiben:

- **Rollen** und **Benutzer:innen** (Konten sperren, zusammenführen)
- **Brands** samt Hostnamen und **Module** ein- und ausschalten
- **Zahlungen** (**Abrechnung**) und der Export für die Buchhaltung
- **Datenanfragen** und **Prüfprotokoll**
- **API-Tokens** und die Betreibereinstellungen

**Brand Admin** darf also alles, was sich einer Brand überhaupt zuweisen lässt,
und das auf seiner Brand. Wer Rollen vergeben, Module schalten oder Zahlungen
einrichten soll, braucht ein Konto mit Betreiberrolle. Nach einem Update gleicht
`permissions:sync` das ab und entfernt solche Berechtigungen von Brand-Rollen.

## Standardrollen einer Brand

Jede Brand bekommt Standardrollen, passend zu ihren aktiven Modulen. Wird ein
Modul eingeschaltet, kommen seine Rollen dazu.

| Rolle | typisch für |
| --- | --- |
| Brand Admin | Leitung der Brand — alles, was Brands zuweisbar ist (nicht die Betreiber-Seiten) |
| Moderator | Moderation von Interaktionen, z. B. Kommentaren |
| Registration Desk | Anmeldungen bearbeiten |
| Shop Manager | Produkte, Bestellungen, Rabatte |
| Entrance Staff, Einlass (Entrance Desk) | Einlasskontrolle |
| Content Editor | Seiten, Menü, Fußzeile |
| Programme Editor | Ablaufplan (Agenda) |
| Gallery Editor | Galerien |
| Tournament Admin, Tournament Desk | Turniere |
| GameOps Operator | Spielserver |
| Planner | Ressourcen und Sitzpläne |
| Resource Desk | Ressourcen vor Ort buchen und Buchungen freigeben |
| Sponsor Manager | Sponsor:innen pflegen |
| Event Sponsors | Sponsor:innen einer Veranstaltung auswählen |
| Staffing Lead | Helferplanung leiten |
| Helper | die Helfenden selbst: Dienstplan sehen, Schichten übernehmen |
| Support Desk | Support-Anfragen |
| FAQ-Redaktion | Hilfe-Seiten (FAQ) pflegen |

Neue Releases können Standardrollen um Berechtigungen erweitern; das passiert
beim Update automatisch. Hast du eine Standardrolle selbst bearbeitet, gilt sie
als **angepasst** und wird nicht mehr automatisch geändert.

## Rollen vergeben

Rollen vergeben ist Sache der Betreiber-Nutzer:innen. Unter **Identität ›
Rollen** (`/admin/roles`) siehst du die Rollen der ausgewählten Brand und wer
sie hat (**Mitglieder**).

1. Die Person braucht ein Konto — sie registriert sich dafür auf einer Brand.
2. Bei der gewünschten Rolle **Einem Konto zuweisen**, Person suchen,
   **Zuweisen**.
3. Entziehen über **Rolle von … entziehen**.

Eigene Rollen legst du mit **Neue Rolle** an und vergibst die Berechtigungen im
nächsten Schritt. Gib Rollen so knapp wie möglich: Die Einlass-Crew braucht
keinen Zugriff auf Bestellungen.

## Benutzer:innen

Unter **Identität › Benutzer:innen** (`/admin/users`) findest du alle Konten.
Dort kannst du ein Konto sperren und wieder entsperren oder zwei Konten
derselben Person zusammenführen.

## Einloggen in die Konsole mit Single Sign-On

Wenn dein Team schon einen Identity Provider nutzt (Authentik, Keycloak,
Entra ID …), kann es sich damit an der Konsole einloggen. Die Einstellungen
findest du in der Seitenleiste in der Gruppe Identity unter **Konsolen-Login**
(`/admin/settings/console-sso`); die Berechtigung dafür hat nur der Betreiber.

- **Verbindung:** Issuer-URL, Client-ID und Client-Secret kommen
  normalerweise aus der Konfiguration (Helm). Ein Wert, den du hier einträgst,
  gilt stattdessen; neben jedem Feld steht, woher der aktuelle Wert kommt.
  Das Secret wird nie angezeigt. **Verbindung testen** liest das
  Discovery-Dokument und die Schlüssel, ohne jemanden einzuloggen; schlägt der
  Test fehl, sagt die Seite nur, dass er fehlgeschlagen ist. Der Identity
  Provider muss über https erreichbar sein. Die Redirect-URL, die du beim
  Identity Provider einträgst, steht oben auf der Seite.
- **Zuordnung Gruppe → Rolle:** Jede Zeile gibt allen, die der Identity
  Provider in diese Gruppe steckt, eine Konsolenrolle. Der Gruppenname muss
  genau so geschrieben sein, wie der Provider ihn schickt. Ohne Zuordnung
  bekommt niemand Zugang. Das erste Einloggen legt das Konto an, aber nur,
  wenn eine Rolle zugeordnet ist. Die Zuordnung speichern kannst du nur, wenn
  du auch Rollen vergeben darfst. Gibt es schon ein Konto mit derselben
  Adresse, wird es verknüpft, wenn der Identity Provider die Adresse als
  bestätigt meldet und das Konto seine Adresse selbst bestätigt hat; sonst
  bricht das Einloggen ab, und ein:e Betreiber-Admin muss es klären.
- **Rollen ändern sich beim nächsten Einloggen.** Nimmst du jemanden aus
  der Gruppe, verliert die Person die Rolle bei ihrem nächsten
  Single-Sign-On-Login; offene Sitzungen behalten sie bis dahin. Rollen,
  die du von Hand vergeben hast, fasst Single Sign-On nie an.
- **Kein zweiter Faktor von Konventix:** Nach Single Sign-On fragt die
  Konsole keine eigene Zwei-Faktor-Bestätigung ab. Darum kümmert sich der
  Identity Provider.
- **Nur SSO:** Dann gibt es Passwort, Passkey und „Passwort vergessen“ an der
  Konsole nur noch für die Notfallkonten aus der Konfiguration (Standard: die
  Adresse aus der Installation). Auf der Login-Seite liegen sie unter
  **Notfallzugang**. Brand-Seiten ändern sich nicht. Ist der Identity
  Provider nicht erreichbar, bleibt das Passwort für alle anderen trotzdem
  zu. Ist er weg und kein Notfallkonto greifbar, kann die Technik
  `php artisan identity:console-sso:disable` ausführen (siehe
  [`docs/operations.md`](../../operations.md)).
- Auf der Seite eines Kontos unter **Benutzer:innen** siehst du, ob es mit
  dem Identity Provider verknüpft ist, und kannst die Verbindung mit
  **Verbindung lösen** entfernen.

## Wenn eine Seite „403“ meldet

- Prüfe, ob in der Brand-Auswahl die richtige Brand gewählt ist — eine Rolle
  auf einer anderen Brand zählt nicht.
- Prüfe unter **Rollen**, ob die Rolle die nötige Berechtigung hat.
- Für Betreiber-Admins nach einem Update: Die Technik kann
  `php artisan permissions:sync` ausführen (siehe
  [`docs/operations.md`](../../operations.md)).

Weiter mit [Rechtstexte und Datenschutz](07-rechtstexte-und-datenschutz.md).
