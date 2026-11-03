# Verkauf (commerce)

Verkauf ist das Geld: was bestellt wurde, was es kostet, was bezahlt ist und was noch offen ist. Dazu gehören Bestellungen mit Rechnungen und Gutschriften, Rabattcodes, ein Shop für Merchandise, Getränke und Snacks samt Abholung, die Kasse am Einlass und der Buchhaltungsexport. Konventix verwahrt nie Geld: Zahlungen gehen direkt auf das Konto des Betreibers.

**Immer aktiv** — gehört zum Grundbestand jeder Brand und lässt sich nicht abschalten (siehe [Eine Brand einrichten](../03-brand-einrichten.md#module)).

## Wer damit arbeitet

- **Brand Admin**: Bestellungen ansehen, Zahlungen buchen, erstatten, Rabatte, Produkte, Abholungen, Kasse.
- **Shop Manager**: Produkte, Produktkategorien, Warteraum und Bestellungen ansehen; kein Buchen, Erstatten oder Rabatte.
- **Operator Admin**: **Abrechnung** (Zahlungsanbieter) und **Buchhaltung**.
- **Gäste**: Shop, Warenkorb, Bezahlen, **Meine Bestellungen**, **Meine Rabatte**.

## Wo du es findest

- **Verkauf › Produkte**, **Produktkategorien**, **Bestellungen**, **Abrechnung**, **Buchhaltung**, **Rabatte**.
- In der Übersicht einer Veranstaltung: die Karte **Umsatz & offene Zahlungen** mit den Links **Abholungen** (sobald es Abholbestellungen gibt) und **Kasse**.
- Öffentlich: **Shop** (`/shop`, im Menü, sobald ein Produkt veröffentlicht ist), **Warenkorb** (`/cart`); im Kontomenü **Meine Bestellungen** und **Meine Rabatte**.

## Wichtige Begriffe

- **Bestellung** — ein Kauf aus Anmeldung oder Warenkorb. Status: **Ausstehend**, **Bezahlt**, **Storniert**, **Checkout abgebrochen**, **Erstattet**, **Zahlung zurückgebucht**.
- **Abgebrochener Checkout** — jemand hat zu bezahlen begonnen und aufgehört, ohne dass etwas schiefging. Er erscheint nicht in der Bestellliste, löst keine Mails aus und wird nach 30 Tagen gelöscht: [Abgebrochene Checkouts](abandoned-checkouts.md).
- **Rechnung** und **Gutschrift** — Konventix stellt beides aus; eine Erstattung erzeugt eine Gutschrift.
- **Rabatt** — ein Preisnachlass mit **Gemeinsamer Code**, **Einmalcodes** oder **Persönliche Codes**; **Art**: **Prozent**, **Preis pro Stück** oder **Betrag**.
- **Abholung** — vorbestellte Ware, die Gäste an der Abholstation des Hallenplans abholen.
- **Warteraum** — eine Warteschlange vor Shop und Anmeldung bei großem Andrang.

## Typische Aufgaben

**Eine Überweisung buchen**

**Verkauf › Bestellungen**, Bereich **Wartet auf Zahlung**, Bestellung öffnen, **Zahlung buchen**. Zahlt jemand zu spät, helfen **Erinnerung senden** und **Frist verlängern**.

**Einen Rabatt anlegen**

1. **Verkauf › Rabatte › Neuer Rabatt**: **Name (für Käufer sichtbar)**, **Art**, **Gültigkeit und Grenzen**, **Wofür er gilt**, **Wer ihn einlösen darf**.
2. Im Reiter **Gutscheincodes** einen **Gemeinsamen Code** festlegen, **Einmalcodes** mit **Erzeugen** anlegen oder **Persönliche Codes** mit **Codes ausgeben** verschicken. Im Reiter **Einlösungen** siehst du, wer ihn genutzt hat.

**Ware zur Abholung ausgeben**

Beim Produkt die **Veranstaltung** wählen, unter **Übergabe** **Abholung bei der Veranstaltung** einstellen und **Veröffentlicht** anhaken. Bestellen kann nur, wer ein Ticket dieser Veranstaltung hat, und der veröffentlichte Hallenplan braucht genau eine **Abholstation**. In **Abholungen** packst du mit der **Kommissionierliste** und übergibst anhand des Abholcodes.

## Gut zu wissen

- Online-Zahlungen (Karte u. ä.) bleiben etwa eine Stunde offen, dann läuft die Bestellung ab. Bei **Überweisung (Vorkasse)** und **Vor Ort** steht eine Frist, die nie automatisch durchgesetzt wird: Überfällige storniert du selbst mit **Alle überfälligen Vorkasse-Bestellungen stornieren**. Überfällige Rechnungen werden täglich geprüft und nach 7, 21 und 42 Tagen in die nächste Mahnstufe gehoben.
- **Bestellung erstatten** schickt das Geld über den Anbieter zurück und erzeugt eine Gutschrift. Ist ein Ticket der Bestellung schon eingecheckt, ist die Erstattung gesperrt.
- Bei Bestellungen über 250 € ohne **Rechnungsadresse** steht **Adresse erforderlich** da; ohne Adresse gibt es noch keine Rechnung.
- Mit eingeschaltetem **Warteraum** stellen sich alle Besucher:innen vor Shop, Warenkorb und Anmeldeformular an; wer Produkte verwalten darf, nie. **Einlass pro Durchgang** und **Einlassfenster (Minuten)** stellst du auf der Karte **Warteraum** der Brand-Seite ein.
- Die **Kasse** bedient nur Bestellungen, die an der Tür auf ihre Zahlung warten (**Bar kassieren** oder **Kartenzahlung buchen**); Laufkundschaft ohne Bestellung kommt später.
- Eine Absage der Veranstaltung erstattet nichts von selbst ([Veranstaltung](event.md)).

## Auf der Demo-Brand ausprobieren

- **Verkauf › Bestellungen** bei **Demo-LAN Vorverkauf**: Bestellungen in jedem Zustand (bezahlt, storniert, erstattet, offen). Emils **Sitzplatz** wartet unter **Wartet auf Zahlung** auf seine Überweisung; sein **Early Bird** auf Rechnung ist überfällig und gemahnt. Eine überfällige Überweisung gehört einem Mitglied: Sie gilt als überfällig, wird aber nie gemahnt.
- **Verkauf › Rabatte**: **Vorverkauf 10 %** (aktiv, Code `DEMO10`), **Sommerfest** (abgelaufen) und **Helferdank** (Einmalcodes, einer eingelöst).
- Bei **Demo-LAN Live** gibt es einen Shop mit Getränken, Snacks und Merch, Abholbestellungen in jedem Zustand (**Abholungen**) und den Vor-Ort-Verkauf an der **Kasse**. Beim **Demo-Turniertag (abgesagt)** gibt es 20 Anmeldungen und zwölf bezahlte Bestellungen: elf sind erstattet, eine ist noch bezahlt.
- Als Frieda kannst du mit einer Stripe-Testkarte kaufen: Die Test-Instanz arbeitet mit Stripe-Testschlüsseln ([Demo-Brand und Testumgebung](../08-demo-brand-und-testumgebung.md), [Zahlungen](../05-zahlungen.md)). Überweisung und Zahlung am Eingang stehen ebenfalls zur Wahl.
- Der **Warteraum** der Brand ist eingerichtet, aber ausgeschaltet: Seine Karte liegt unter **Plattform › Brands › Konventix Demo** (nur Betreiber). Schalte ihn nur ein, wenn du ihn ausprobieren willst.

## Weiterlesen

- [Zahlungen](../05-zahlungen.md), [Anmeldung](registration.md), [Einlass](admission.md), [Ressourcen](resources.md), [Nachrichten](messaging.md)
- [Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)
- Für Entwickler:innen: [`app-modules/commerce/SPEC.md`](../../../../app-modules/commerce/SPEC.md); zum „Warum“ [ADR-0006](../../../decisions/0006-commerce-owns-order-state.md), [ADR-0007](../../../decisions/0007-payments-connect-per-organizer.md)
