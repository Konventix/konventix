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

## Wenn eine Seite „403“ meldet

- Prüfe, ob in der Brand-Auswahl die richtige Brand gewählt ist — eine Rolle
  auf einer anderen Brand zählt nicht.
- Prüfe unter **Rollen**, ob die Rolle die nötige Berechtigung hat.
- Für Betreiber-Admins nach einem Update: Die Technik kann
  `php artisan permissions:sync` ausführen (siehe
  [`docs/operations.md`](../../operations.md)).

Weiter mit [Rechtstexte und Datenschutz](07-rechtstexte-und-datenschutz.md).
