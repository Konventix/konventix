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
| Shop Manager | Produkte und Warteraum pflegen, Bestellungen ansehen (keine Rabatte, Buchungen oder Erstattungen) |
| Entrance Staff, Einlass (Entrance Desk) | Einlasskontrolle |
| Content Editor | News und Ankündigungen schreiben (nicht veröffentlichen; keine Seiten, kein Menü, keine Fußzeile) |
| Programme Editor | Ablaufplan (Agenda) |
| Gallery Editor | Galerien |
| Tournament Admin, Tournament Desk | Turniere |
| GameOps Operator | Spielserver |
| Planner | Ressourcen und Sitzpläne |
| Resource Desk | Ressourcen vor Ort buchen und Buchungen freigeben |
| Sponsor Manager | Sponsor:innen pflegen, Medienbibliothek ansehen |
| Event Sponsors | Sponsor:innen einer Veranstaltung auswählen |
| Staffing Lead | Helferplanung leiten |
| Helper | die Helfenden selbst: Dienstplan sehen, Schichten übernehmen |
| Support Desk | Support-Anfragen |
| FAQ-Redaktion | Hilfe-Seiten (FAQ) pflegen |

Wer Rabatte anlegen, Beiträge veröffentlichen oder Seiten, Menü und Fußzeile
bearbeiten soll, braucht **Brand Admin** oder eine eigene Rolle mit diesen
Berechtigungen; **Shop Manager** und **Content Editor** reichen dafür nicht.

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

## Schutz vor Bots

Registrierung und Anmeldung sind geschützt, ohne dass Besucher etwas tun müssen
(#767, #768, #769). Das Registrierungsformular trägt ein verstecktes Feld und
einen Zeitstempel: Ein Formular, das in unter drei Sekunden abgeschickt wird
oder bei dem das versteckte Feld ausgefüllt ist, wird abgewiesen, ohne ein
Konto anzulegen oder eine Mail zu senden. Eine Registrierung von einem
Tor-Ausgangsknoten wird mit dem Hinweis abgewiesen, sich an den Support zu
wenden; die Anmeldung über Tor funktioniert weiterhin. Und nach 20
fehlgeschlagenen Anmeldungen für eine Adresse innerhalb einer Stunde, von
beliebig vielen Geräten aus, werden weitere falsche Passwörter für diese
Adresse sofort abgewiesen; das richtige Passwort funktioniert immer, niemand
kann ein Konto durch Raten aussperren. Wird jemand versehentlich abgewiesen, lädt er die Seite neu und
versucht es noch einmal. Das Plattform-Dashboard zeigt die Abweisungen; die
drei Schutzmaßnahmen werden über Umgebungsvariablen geschaltet, siehe
`docs/operations.md`, Abschnitt "Bot protection on sign-up and sign-in".

## Einloggen mit Steam und Discord

Unter **Identität › Login-Anbieter** (`/admin/settings/sign-in`) legst du je
Anbieter fest, ob sich Leute damit **registrieren** (ein Konto anlegen),
**einloggen** und es unter *Verknüpfte Konten* mit ihrem Konto **verbinden**
dürfen. Jeder Schalter steht auf **Standard (Konfiguration: an/aus)** — dem
Wert der Installation (`social.providers.*` im Helm-Chart) — oder auf **An** /
**Aus**; das gilt dann für jede Brand. Registrieren setzt Einloggen voraus:
Ist Einloggen aus, ist auch Registrieren aus.

- **Discord** braucht eine Discord-Anwendung (siehe
  [`docs/operations.md`](../../operations.md), „Sign-in providers“). **Client-ID**
  und **Client-Secret** kommen aus der Installation oder werden hier
  eingetragen; das Client-Secret und der Web-API-Key werden verschlüsselt
  gespeichert, und kein Zugangswert wird je wieder angezeigt. **Entfernen**
  lässt wieder den Wert der Installation gelten. Solange nicht beide gesetzt sind, ist Discord **nicht verfügbar**
  und wird nirgends angeboten, egal was die Schalter sagen. Die Karte zeigt
  die **Callback-URLs**, die du in der Discord-Anwendung einträgst — eine pro
  Brand-Domain-Host und eine für die Konsole; Discord nimmt höchstens zehn.
- **Steam** braucht nichts. Der optionale **Web-API-Schlüssel** bringt
  Anzeigename und Avatar in eine Steam-Registrierung.

Schaltest du Einloggen aus, siehst du, wie viele aktive Konten keinen anderen
Weg hinein haben (kein Passwort, kein Passkey, kein anderer Anbieter), und
wirst vorher gefragt. Diese Leute können „Passwort vergessen?“ nutzen — jedes
über einen Anbieter angelegte Konto hat eine echte Adresse.

Eine Brand kann abweichen: siehe [Eine Brand einrichten](03-brand-einrichten.md#login-anbieter).
Die Login-Seite der Konsole nutzt immer die Werte dieser Seite. Eine Disziplin,
die ein verbundenes Discord-Konto verlangt, funktioniert nur auf Brands, die
das Verbinden mit Discord anbieten.

## Einloggen in die Konsole mit Single Sign-On

Wenn dein Team schon einen Identity Provider nutzt (Authentik, Keycloak,
Entra ID …), kann es sich damit an der Konsole einloggen. Die Einstellungen
findest du in der Seitenleiste in der Gruppe Identity unter **Konsolen-Login**
(`/admin/settings/console-sso`); die Berechtigung dafür hat nur der Betreiber. Sie wirkt nur zusammen mit der
Rollenverwaltung: Wer den Identity Provider festlegt, bestimmt, wer sich
einloggt, und das ist so mächtig wie Rollen vergeben. Ohne Rollenverwaltung
siehst du die Verbindung nur gelesen.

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
  du auch Rollen vergeben darfst (für die Verbindung gilt dasselbe). Gibt es schon ein Konto mit derselben
  Adresse, wird es verknüpft, wenn der Identity Provider die Adresse als
  bestätigt meldet und das Konto seine Adresse selbst bestätigt hat; sonst
  bricht das Einloggen ab, und eine Person mit der Betreiber-Admin-Rolle muss es klären.
- **Rollen ändern sich beim nächsten Einloggen.** Nimmst du jemanden aus
  der Gruppe, verliert die Person die Rolle bei ihrem nächsten
  Single-Sign-On-Login; offene Sitzungen behalten sie bis dahin. Rollen,
  die du von Hand vergeben hast, fasst Single Sign-On nie an.
- **Beim Identity Provider entfernt:** Löschst oder deaktivierst du jemanden
  nur im Identity Provider, merkt Konventix das erst beim nächsten
  Single-Sign-On-Login, und der kommt nicht mehr. Offene Sitzungen bleiben
  deshalb gültig, bis sie ablaufen. Mit „Nur SSO“ ist das Passwort ohnehin
  gesperrt; ohne „Nur SSO“ kann sich die Person weiter mit ihrem Passwort
  einloggen. Soll der Zugang sofort enden, sperr das Konto zusätzlich unter
  **Benutzer:innen**.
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
- **Kein Zurücksetzen für unbestätigte Konten:** Ein Konto, das Single Sign-On
  angelegt hat und dessen Adresse der Identity Provider nicht bestätigt hat,
  bekommt keinen Link zum Zurücksetzen des Passworts. Die Person loggt sich
  über den Identity Provider ein; die Adresse bestätigt sie über den
  normalen Bestätigungsablauf.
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
