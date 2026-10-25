# Eine Brand einrichten

Brands verwaltest du unter **Plattform › Brands** (`/admin/brands`). Hast du bei
der Installation schon eine Brand angelegt, öffnest du sie hier; sonst legst
du mit **Neue Brand** eine an.

> Brands, Hostnamen und Module verwalten nur Betreiber-Nutzer:innen. Brand-Teams
> sehen diese Seiten nicht (siehe [Rollen](06-rollen-und-benutzer.md)).

## Details und Hostnamen

Die Karte **Details** enthält **Name**, **Slug**, **Währung** und **Sprache**.
Die Sprache ist die, in der die Website Gäste anspricht und in der deine
Texte als geschrieben gelten. **Standard des Betreibers** übernimmt die
Standardsprache aus den Betreibereinstellungen.

Unter **Hostnamen** trägst du jeden Domainnamen ein, unter dem die Brand
erreichbar sein soll (**Host hinzufügen**). Der erste Host ist der primäre.

- Der Hostname muss per DNS auf die Instanz zeigen; erst dann lädt die Seite.
- **Host entfernen** wirkt sofort: Die Brand wird unter diesem Namen nicht mehr
  ausgeliefert.

## Darstellung und Design

Unter **Darstellung** lädst du **Logo (heller Modus)**, optional **Logo
(dunkler Modus)** und das **Favicon** (quadratisches PNG oder SVG) hoch, dann
**Darstellung speichern**.

Farben und Schriften stellst du im **Design-Editor** der Brand ein (Link auf
der Brand-Seite, `/admin/brands/<brand>/theme`). Vorlagen und eigene
Schriftdateien verwaltest du unter **Theming › Designs** und **Theming ›
Schriften**. Ein Design färbt die gesamte Brand-Website um, in hellem und
dunklem Modus.

## Module

Die Karte **Module** listet, was die Brand anbietet. Kernel- und Core-Module
sind **Immer aktiv**. Alle weiteren Module sind bei einer neuen Brand
ausgeschaltet. Schalte nur ein, was die Brand wirklich nutzt, und klicke
**Module speichern**.

| Modul | wofür |
| --- | --- |
| Agenda | veröffentlichtes Programm einer Veranstaltung |
| Community | Gemeinschaft der Teilnehmenden zwischen den Veranstaltungen |
| Competition | Turniere und Wettbewerbe |
| Extensibility | Zugriff für externe Programme über die Token-API |
| FAQ | Hilfe-Seiten unter `/help` mit Fragen und Kategorien |
| Game Ops | Technik hinter den Turnier-Matches, z. B. Spielserver |
| Gallery | Fotogalerien |
| Newsletter | Mailing-Listen mit Opt-in; noch in Vorbereitung, der Schalter hat derzeit keine Funktion |
| Resources | alles, was begrenzt ist und gebucht wird, z. B. Sitzplätze |
| Sponsoring | Sponsor:innen und wo sie gezeigt werden |
| Staffing | Helfende und ihre Schichten |

Ausschalten versteckt das Modul nur für diese Brand; die Daten bleiben
erhalten und sind nach dem Wiedereinschalten wieder da. Beim Einschalten legt
Konventix die passenden Standardrollen des Moduls auf der Brand an (siehe
[Rollen](06-rollen-und-benutzer.md)).

Unter **Funktionen** stehen Schalter für Funktionen ohne eigenes Modul,
derzeit der **Warteraum** für Verkaufsstarts mit hohem Andrang.

## Zahlung

**Vorausgewählte Zahlungsart** ist die Zahlungsart, die der Checkout vorab
ankreuzt, aus den Anbietern, die diese Brand verbunden hat (siehe
[Zahlungen](05-zahlungen.md)). Die zahlende Person kann trotzdem eine andere
wählen, und eine Anmeldeart kann eine eigene Vorauswahl festlegen; eine
Zahlungsart, die die Positionen im Warenkorb nicht erlauben, wird nie
vorausgewählt. Ohne Vorauswahl kreuzt der Checkout die erste angebotene
Zahlungsart an. Rechnung kann nicht die Vorauswahl der Brand sein, sie wird je
Anmeldeart gewählt. Trennst du den gewählten Anbieter später, bleibt die
Einstellung stehen und wird als *nicht verbunden* markiert, bis du sie änderst;
der Checkout ignoriert sie solange.

**Frist für erneute Zahlung (Tage)** legt fest, wie lange eine Person Zeit hat,
zurückgebuchtes Geld (Lastschrift-Rückgabe, verlorene Rückbuchung) erneut zu
zahlen, bevor die Bestellung storniert wird. Wurde das Ticket schon beim
Einlass benutzt, wird nicht storniert, sondern eine offene Forderung angelegt.

## Login-Anbieter

Die Karte **Einloggen mit Steam und Discord** legt je Anbieter fest, ob sich
Leute **auf dieser Brand** registrieren, einloggen und ihr Konto verbinden
dürfen. **Wie Betreiber** folgt **Identität › Login-Anbieter**
([Rollen und Benutzer:innen](06-rollen-und-benutzer.md#einloggen-mit-steam-und-discord));
**An** / **Aus** überschreibt es hier. Nur Betreiber-Nutzer:innen sehen die
Karte.

## Fußzeile, Seiten und Menü

Unter **Inhalte** baust du die öffentliche Website der Brand:

- **Seiten** — eigene Inhaltsseiten, z. B. Impressum, Anfahrt, FAQ.
- **Menü** — die Hauptnavigation der Brand.
- **Fußzeile** — Links und Spalten am Seitenende. Die Version der Instanz
  (nur Haupt- und Nebenversion, z. B. „Version 0.34“) ist ein Block in der
  ersten Spalte; verschiebe, benenne oder lösche ihn wie jeden anderen Block.

Bilder und Dateien für Seiten und Beiträge liegen nicht hier, sondern in der
Gruppe **Plattform** unter **Medien**.

> **Impressum und Datenschutz in Mails:** Konventix übernimmt Fußzeilen-Links,
> deren Beschriftung „Impressum“/„Imprint“ bzw. „Datenschutz“/„Privacy“
> enthält, automatisch in die Fußzeile jeder Mail. Lege beide Links in der
> Fußzeile an, bevor die ersten Mails verschickt werden.

Weiter mit [Mail](04-mail.md).
