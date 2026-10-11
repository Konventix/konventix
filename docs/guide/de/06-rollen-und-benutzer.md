# Rollen und Benutzer:innen

## Wie Berechtigungen funktionieren

Wer in der Admin-Konsole was darf, regeln **Rollen**. Eine Rolle bündelt
Berechtigungen und gilt immer für einen Bereich:

- **Betreiberebene** — ab Werk eine Rolle, **Operator Admin**. Wer sie hat,
  darf alles und sieht alle Brands.
- **Brand-Ebene** — Rollen gelten nur auf der Brand, auf der sie vergeben
  wurden. Wer auf Brand A „Shop Manager“ ist, hat auf Brand B keine Rechte,
  solange dort keine Rolle vergeben ist.

Brand-Nutzer:innen wählen in der Konsole oben die Brand aus, auf der sie
arbeiten. Was sie sehen, richtet sich nach ihren Rollen auf genau dieser
Brand.

## Standardrollen einer Brand

Jede Brand bekommt Standardrollen, passend zu ihren aktiven Modulen. Wird ein
Modul eingeschaltet, kommen seine Rollen dazu.

| Rolle | typisch für |
| --- | --- |
| Brand Admin | Leitung der Brand — darf auf der Brand alles |
| Moderator | Moderation von Interaktionen, z. B. Kommentaren |
| Registration Desk | Anmeldungen bearbeiten |
| Shop Manager | Produkte, Bestellungen, Rabatte |
| Entrance Staff, Einlass | Einlasskontrolle |
| Content Editor | Seiten, Menü, Fußzeile |
| Programme Editor | Ablaufplan (Agenda) |
| Gallery Editor | Galerien |
| Tournament Admin, Tournament Desk | Turniere |
| GameOps Operator | Spielserver |
| Planner | Ressourcen und Sitzpläne |
| Sponsor Manager | Sponsor:innen pflegen |
| Event Sponsors | Sponsor:innen einer Veranstaltung auswählen |
| Staffing Lead | Helferplanung leiten |
| Helper | die Helfenden selbst: Dienstplan sehen, Schichten übernehmen |
| Support Desk | Support-Anfragen |

Neue Releases können Standardrollen um Berechtigungen erweitern; das passiert
beim Update automatisch. Hast du eine Standardrolle selbst bearbeitet, gilt sie
als **angepasst** und wird nicht mehr automatisch geändert.

## Rollen vergeben

Unter **Identität › Rollen** (`/admin/roles`) siehst du die Rollen der
ausgewählten Brand und wer sie hat (**Mitglieder**).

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

## Wenn eine Seite „403“ meldet

- Prüfe, ob in der Brand-Auswahl die richtige Brand gewählt ist — eine Rolle
  auf einer anderen Brand zählt nicht.
- Prüfe unter **Rollen**, ob die Rolle die nötige Berechtigung hat.
- Für Betreiber-Admins nach einem Update: Die Technik kann
  `php artisan permissions:sync` ausführen (siehe
  [`docs/operations.md`](../../operations.md)).

Weiter mit [Rechtstexte und Datenschutz](07-rechtstexte-und-datenschutz.md).
