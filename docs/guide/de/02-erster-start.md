# Erster Start

## Installation

Konventix wird mit dem Helm-Chart `konventix-helm` installiert. Das Chart
richtet die Instanz beim ersten Installieren selbst ein, wenn du den Block
`install` in den Values füllst:

```yaml
install:
  enabled: true
  operatorName: "Mein Verein e.V."
  adminHost: admin.example.org      # Hostname der Admin-Konsole
  adminEmail: admin@example.org     # erstes Admin-Konto
  passwordSecret:
    name: konventix-install          # Secret mit KONVENTIX_ADMIN_PASSWORD
  brandName: "Meine LAN"             # optional, immer zusammen mit brandDomain
  brandDomain: www.meine-lan.de
```

Das Passwort steht nie in den Values, sondern in einem Kubernetes-Secret.

Ohne Helm (oder um nachträglich etwas zu ergänzen) läuft derselbe Schritt per
Kommando:

```sh
KONVENTIX_ADMIN_PASSWORD='…' php artisan konventix:install \
  --operator-name="Mein Verein e.V." \
  --admin-host=admin.example.org \
  --admin-email=admin@example.org \
  --brand-name="Meine LAN" --brand-domain=www.meine-lan.de
```

Der Befehl darf beliebig oft laufen; was schon existiert, bleibt unverändert.
Ein vergessenes Admin-Passwort setzt `--reset-admin-password` neu.

Die Einrichtung legt an:

- den **Betreiber** mit seinem Admin-Host,
- die Rolle **Operator Admin** und das erste Admin-Konto mit dieser Rolle,
- auf Wunsch die erste **Brand** mit ihrem Hostnamen,
- die Signaturschlüssel für Einlass-Tickets,
- **Platzhalter** für Teilnahmebedingungen, Widerrufsbelehrung und
  Datenschutzerklärung. Diese musst du vor dem ersten Verkauf ersetzen
  (siehe [Rechtstexte](07-rechtstexte-und-datenschutz.md)).

> **DNS:** Admin-Host und jeder Brand-Hostname müssen auf die Instanz zeigen,
> bevor du sie im Browser öffnen kannst.

## Erste Anmeldung

Öffne `https://<admin-host>/admin` und melde dich mit der E-Mail-Adresse und
dem Passwort aus der Installation an. Du landest in der **Übersicht** der
Admin-Konsole. Links findest du die Menügruppen, z. B. **Plattform**,
**Identität**, **Inhalte**, **Verkauf**, **Nachrichten** und **Compliance**.

## Betreibereinstellungen

Unter **Plattform › Betreiber** (`/admin/settings/operator`) pflegst du, was
für die ganze Instanz gilt:

- **Name** und **Rechtlicher Name**, Anschrift — erscheinen auf Rechnungen und
  in Rechtstexten.
- Steuerangaben: USt-IdNr. bzw. Kleinunternehmerregelung (§ 19 UStG).
- **Standardsprache**, Datums- und Zeitformat.
- **Besucher:innen dürfen Konten anlegen** — schaltet die öffentliche
  Registrierung ein oder aus. Bestehende Konten können sich weiter anmelden.
  Ist die Registrierung in der Instanz-Konfiguration gesperrt
  (`SIGNUPS_ENABLED=false`, typisch für Testsysteme), zeigt die Konsole das
  neben dem Schalter an, und der Schalter hat keine Wirkung.
- **Token-API aktiviert** — nur nötig, wenn externe Programme über API-Tokens
  zugreifen sollen (**API-Tokens**, `/admin/settings/api-tokens`). Dafür gibt
  es optional einen eigenen API-Host (`--api-host` bzw. Chart-Wert
  `install.apiHost`); er muss sich vom Admin-Host und von allen Brand-Domains
  unterscheiden.

Weiter mit [Eine Brand einrichten](03-brand-einrichten.md).
