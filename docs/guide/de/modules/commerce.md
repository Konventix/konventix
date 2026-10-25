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

- **Bestellung** — ein Kauf aus Anmeldung oder Warenkorb. Status: **Ausstehend**, **Bezahlt**, **Storniert**, **Erstattet**, **Zahlung zurückgebucht**.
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

- **Verkauf › Bestellungen** bei **Demo-LAN Vorverkauf**: bezahlte, stornierte und erstattete Bestellungen, Emils Überweisung unter **Wartet auf Zahlung** und eine überfällige mit Mahnstufe.
- **Verkauf › Rabatte**: ein aktiver, ein abgelaufener und ein bereits eingelöster Rabatt.
- Bei **Demo-LAN Live** gibt es einen Shop mit Getränken und Snacks, Abholbestellungen in jedem Zustand (**Abholungen**) und den Vor-Ort-Verkauf an der **Kasse**. Beim **Demo-Turniertag (abgesagt)** sind die meisten Erstattungen erledigt, eine steht noch aus.
- Als Frieda kannst du, sofern Stripe im Testmodus verbunden ist, mit einer Stripe-Testkarte kaufen ([Zahlungen](../05-zahlungen.md)).
- Der **Warteraum** der Brand ist eingerichtet: siehe seine Karte unter **Plattform › Brands › Konventix Demo**.

## Weiterlesen

- [Zahlungen](../05-zahlungen.md), [Anmeldung](registration.md), [Einlass](admission.md), [Ressourcen](resources.md), [Nachrichten](messaging.md)
- [Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)
- Für Entwickler:innen: [`app-modules/commerce/SPEC.md`](../../../../app-modules/commerce/SPEC.md); zum „Warum“ [ADR-0006](../../../decisions/0006-commerce-owns-order-state.md), [ADR-0007](../../../decisions/0007-payments-connect-per-organizer.md)
