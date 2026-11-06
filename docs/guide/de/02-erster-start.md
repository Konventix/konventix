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

## Die Konsole durchsuchen

Das Feld oben in der Seitenleiste kann zweierlei. **Tippen** filtert das Menü
und sendet nichts. Um die Inhalte zu durchsuchen, drückst du **Enter** oder den
**Such-Knopf** im Feld; oben im gefilterten Menü erscheint außerdem die Zeile
**Alles durchsuchen nach „…“**, auch wenn kein Menüpunkt passt.

Die Suche öffnet sich als Palette über der Seite und folgt dann deiner Eingabe:
ab zwei Zeichen, nach einer kurzen Pause. Die Ergebnisse sind nach Art gruppiert
(Benutzer, Veranstaltungen, Veranstaltungsorte und, sobald sie dazukommen, die
Inhalte der übrigen Module), jede Gruppe mit ihrer Anzahl. Die Chips darüber
filtern nach Art, und **Alle 12** unter einer Gruppe zeigt die ganze Gruppe.
Passende Menüpunkte erscheinen als eigene Gruppe. Ein Treffer auf eine Kennung
oder Nummer steht als **Genauer Treffer** ganz oben. Mit den Pfeiltasten
wählst du, mit **Enter** öffnest du, mit **Esc** schließt du; der Fokus kehrt
dorthin zurück, wo du warst. Auf dem Handy füllt die Palette den Bildschirm.

Die Suche verzeiht Tippfehler und Akzente: „muller“ findet „Müller“, „weiss“
findet „Weiß“, und ein etwas anders geschriebener Name („Lindkvist“ für
„Lindqvist“) wird gefunden, wenn nichts genau passt. Sie liest auch die langen
Texte (Neuigkeiten, Antworten, Beschreibungen, Regeln, Supportnachrichten)
Wort für Wort und zeigt die Stelle, an der sie deine Wörter gefunden hat.
Kennungen und Nummern müssen genau stimmen.

**Wo gesucht wird:** in allem, was du sehen darfst. Eine Person auf
Betreiberebene durchsucht alle Brands des Betreibers, eine Person mit Rollen auf
einzelnen Brands nur die oben gewählte Brand. **Suchen in** schränkt das auf die
gewählte Brand oder das gewählte Event ein, erweitert es aber nie. Du bekommst
nur Ergebnisse zu dem, was du auch sonst in der Konsole lesen darfst; eine
entzogene Rolle zeigt sich bei der nächsten Suche. **Als Seite öffnen** zeigt
dieselben Ergebnisse als Seite (`/admin/search?q=…`), und **Zurück** bringt dich
dorthin zurück, wo du warst.

Das Audit-Log hält ohne den Suchtext fest, wer wann gesucht hat und wie viele
Ergebnisse es waren, sobald personenbezogene Daten darunter waren (etwa
Benutzer).

## Tastenkürzel

Die Konsole nutzt die Tasten, die auch andere Seiten wie GitHub und GitLab
verwenden. Sie öffnen nur eine Seite oder einen Dialog und ändern nie etwas.
Mit **?** siehst du die Liste, die für dich gilt.

| Tasten | Wirkung |
|---|---|
| **?** | Zeigt die Liste der Tastenkürzel |
| **/** oder **s** | Setzt den Fokus ins Suchfeld der Seitenleiste (oder öffnet die Such-Palette, wenn die Seitenleiste eingeklappt oder geschlossen ist) |
| **Strg+K** (**Cmd+K** auf dem Mac) | Öffnet die Such-Palette |
| **Strg+B** (**Cmd+B** auf dem Mac) | Blendet die Seitenleiste ein oder aus |
| **Esc** | Schließt den geöffneten Dialog oder die Palette. Im Suchfeld leert die Taste den Text und verlässt das Feld. Nach einem Tastenkürzel entfernt sie den Fokusrahmen um die Seite. |
| **g**, dann ein Buchstabe | Springt zu einem Bereich: **g d** Übersicht, **g e** Events, **g o** Bestellungen, **g r** Anmeldungen, **g s** Einsatzplanung, **g c** Wettbewerbe, **g u** Benutzer, **g n** Inhalte, **g m** Nachrichten, **g g** Game-Server, **g h** Support-Anfragen, **g t** Anmeldearten, **g p** Galerien, **g i** Produkte, **g l** Planansicht, **g k** Rabatte, **g v** Veranstaltungsorte, **g b** Brands, **g a** Prüfprotokoll, **g q** Warteschlangen. Eine Taste gibt es nur für Bereiche, die die Person öffnen darf. |

Die Buchstaben stehen in der Seitenleiste neben den Menüpunkten und bei den
Menü-Treffern der Palette. Was du nicht öffnen darfst, hat keine Taste. Nach
**g** hast du eine Sekunde für den Buchstaben.

Einzelne Tasten schweigen, solange du in ein Feld tippst, ein Dialog offen ist,
Strg, Alt oder Cmd gedrückt ist und im Sitzplan-Editor, der eigene Tasten hat.
Sie folgen den Buchstaben, die auf deiner Tastatur stehen, andere
Tastaturbelegungen funktionieren also.

**Einzelne Tasten ausschalten:** Öffne in der Konsole dein Konto-Menü, dann
**Konto** (die Profileinstellungen), und entferne das Häkchen bei
**Tastenkürzel mit einer einzelnen Taste in der Admin-Konsole verwenden**. Das
wird pro Konto gespeichert und ist standardmäßig an. Auf Brand-Seiten erscheint
der Schalter nicht. **Strg/Cmd+K** funktioniert auch dann weiter.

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
