# Identität (identity)

Identität kümmert sich um das Konto einer Person: Registrierung, Login mit Passwort, Passkey, Steam oder Discord, Zwei-Faktor-Schutz, Profil und Sitzungen. Für das Team gehört dazu die Kontoverwaltung: Konten sperren, doppelte Konten zusammenführen, Login-Anbieter und Single Sign-On für die Konsole einstellen.

**Immer aktiv** — gehört zum Grundbestand jeder Brand und lässt sich nicht abschalten (siehe [Eine Brand einrichten](../03-brand-einrichten.md#module)).

## Wer damit arbeitet

- **Alle Gäste** pflegen ihr eigenes Konto und Profil.
- **Operator Admin** verwaltet Konten, Login-Anbieter und den Konsolen-Login. Diese Berechtigungen gibt es nur auf Betreiberebene, auch **Brand Admin** hat sie nicht ([Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)).

## Wo du es findest

- Konsole: **Identität › Benutzer:innen**, **Login-Anbieter**, **Konsolen-Login**. Auch **Rollen** steht in dieser Gruppe.
- Für jedes Konto: im Benutzermenü **Konto** und **Einstellungen** mit **Profil**, **Sicherheit**, **Verknüpfte Konten**, **Benachrichtigungen**, **Datenschutz** und **Darstellung**.

## Wichtige Begriffe

- **Konto** — gilt für den ganzen Betreiber: Wer sich auf einer Brand registriert hat, meldet sich mit demselben Konto auch auf jeder anderen Brand des Betreibers an.
- **Mitgliedschaft** — die Verbindung eines Kontos zu einer Brand; Rollen hängen an ihr.
- **Kontostatus** — **Aktiv**, **Gesperrt**, **Anonymisiert** oder **Zusammengeführt**.
- **Profil** — **Benutzername**, **Motto**, Status-Emoji, Links, Avatar und Banner. **Wer deine Profilseite sehen kann**: **Öffentlich**, **Intern** oder **Nur Veranstaltung**.
- **Login-Anbieter** — Steam und Discord als zusätzlicher Weg ins Konto.

## Typische Aufgaben

**Das eigene Konto absichern**

1. Benutzermenü › **Einstellungen** › **Sicherheit**.
2. **Passwort ändern**, **Zwei-Faktor-Authentifizierung aktivieren** und mit **Passkey hinzufügen** einen Passkey anlegen. Unter **Sitzungen** meldest du mit **Andere Sitzungen abmelden** fremde Geräte ab.

**Ein Konto sperren oder entsperren**

**Identität › Benutzer:innen**, Konto öffnen, **Konto sperren** mit **Grund**; später **Konto entsperren**.

**Ein doppeltes Konto zusammenführen**

1. Öffne das Konto, das bleiben soll.
2. Unter **Konten zusammenführen** die Adresse des anderen Kontos bei **Anderes Konto** eintragen, **Zusammenführung prüfen**.
3. Passt die Vorschau, **In dieses Konto zusammenführen**.

## Gut zu wissen

- Eine Sperre weist den nächsten Login ab; bestehende Sitzungen werden dabei nicht beendet.
- Zusammenführen lässt sich nicht rückgängig machen. Es überträgt Anmeldungen, Bestellungen, Tickets, Mitgliedschaften und Rollen, schließt das andere Konto und schickt beiden Adressen eine Mail. Ist derselbe Anbieter (z. B. Steam) mit beiden Konten verbunden, löst du zuerst eine Verbindung.
- Sitzungen und Passkeys gelten je Brand-Adresse: Ein Passkey von einer Brand loggt dich auf einer anderen Brand des Betreibers nicht ein.
- Eine als unzustellbar markierte Adresse gilt als unbestätigt; die Person muss eine neue angeben. Filter: **Unzustellbar**.
- Ob Gäste sich selbst registrieren dürfen, schaltest du unter **Plattform › Betreiber** ([Erster Start](../02-erster-start.md#betreibereinstellungen)).
- Teilnehmerliste und Sitzplan nennen eine Person nur, wenn sie im Profil zugestimmt hat und die Veranstaltung Namen erlaubt.

## Auf der Demo-Brand ausprobieren

Die Demo-Konten haben die Adresse `<name>@demo.konventix.invalid` und den Benutzernamen `demo-<name>`; das gemeinsame Passwort wird beim ersten Einspielen der Demo-Daten einmal ausgegeben (frag, wer sie eingespielt hat). Mails an diese Adressen kommen nie an ([Demo-Brand und Testumgebung](../08-demo-brand-und-testumgebung.md)). Die 150 Mitglieder mit der Adresse `demo-member-NNN@demo.konventix.invalid` sind nur zum Ansehen, ihr Passwort ist unbrauchbar.

- **Anna** — Teilnehmerin mit Sitzplatz bei **Demo-LAN Live** (eingecheckt) und **Demo-LAN Vorverkauf**, öffentliches Profil.
- **Ben** — Clan-Captain mit einer 10er Reihe bei beiden Veranstaltungen.
- **Clara** — Helferin (Rolle **Helper**).
- **David** — Spieler, Teamcaptain im laufenden Turnier bei **Demo-LAN Live**.
- **Emil** — Käufer mit einer überfälligen Rechnung und einer offenen Überweisung.
- **Frieda** — frisches Konto ohne Tickets; ihr Profil sehen nur Teilnehmende der Veranstaltung (**Nur Veranstaltung**).
- **Hanna** — Einlass (Rolle **Entrance Staff**).

Melde dich als Frieda und als Hanna an und vergleiche, was jede sieht. Wenn du **Operator Admin** bist, öffne **Identität › Benutzer:innen**: Ein Konto ist gesperrt, zwei Konten gelten als Dublette und eignen sich zum Üben des Zusammenführens (erst **Zusammenführung prüfen**), und bei einem dritten ist die Adresse unzustellbar (Filter **Unzustellbar**).

## Weiterlesen

- [Rollen und Benutzer:innen](../06-rollen-und-benutzer.md) (Login-Anbieter und Konsolen-Login im Detail), [Mail](../04-mail.md)
- [Compliance](compliance.md) (Datenschutzeinstellungen), [Plattform](platform.md)
- Für Entwickler:innen: [`app-modules/identity/SPEC.md`](../../../../app-modules/identity/SPEC.md); zum „Warum“ der betreiberweiten Konten [ADR-0016](../../../decisions/0016-global-accounts-per-operator.md)
