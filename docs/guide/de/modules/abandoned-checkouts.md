# Abgebrochene Checkouts

Wer auf einen Tickettyp klickt, zum Bezahlen weitergeleitet wird und dann das
Fenster schließt, hat nie etwas bestellt. Bis Version 0.36 sah das trotzdem aus
wie eine stornierte Bestellung und löste dringende Mails an alle Admins aus.
Seit 0.37.0 ist ein solcher Vorgang ein **abgebrochener Checkout**: ein eigener
Status, ausgeblendet in den Listen, ohne Mails an dich und an die Käufer:in und
nach 30 Tagen gelöscht. Die Seite gehört zu [Verkauf (commerce)](commerce.md)
und [Anmeldung (registration)](registration.md).

**Immer aktiv** (Teil von Verkauf und Anmeldung).

## Wer damit arbeitet

- **Brand Admin** und **Shop Manager** sehen Bestellungen und damit auch die
  abgebrochenen Checkouts der Brand.
- Wer Anmeldungen verwalten darf, sieht sie auch in der Anmeldeliste.
- **Gäste** sehen ihre eigenen unter **Meine Bestellungen**.
- Die Tageszusammenfassung geht an Stufe 1 der Benachrichtigungskette
  (standardmäßig die Operator Admins), siehe
  [Benachrichtigungen und Bereitschaft](../09-benachrichtigungen-und-bereitschaft.md).

## Was als abgebrochen gilt

Ein Checkout ist abgebrochen, wenn die Bestellung offen war und nichts davon je
mehr war als jemand, der eine Zahlungsseite angesehen hat:

- Es wurde nichts bezahlt und es gibt keine Rechnung und keine Gutschrift.
- Niemand hat eine Zahlung gebucht oder erwartet (Überweisung, Zahlung vor Ort).
- Alle Zahlungsversuche endeten ohne Fehler der Käufer:in: Die Zahlungsseite lief
  ab (Stripe, Mollie, Unzer), die Käufer:in hat dort abgebrochen oder gleich eine
  neue Zahlungsseite für dieselbe Bestellung geöffnet. Oder es gab gar keinen
  Versuch.

Die Bestellung wird abgebrochen, wenn die Gnadenfrist von etwa einer Stunde
vorbei ist. Registrierung und Kontingent werden dabei freigegeben.

Ein **echter Fehlschlag** (die Karte wurde abgelehnt, die Zahlung ist
fehlgeschlagen) ist kein Abbruch: Die Bestellung bleibt **Storniert**, du wirst
über die Benachrichtigungskette informiert, und die Käufer:in bekommt höchstens
eine Mail pro Bestellung.

## Wo du sie findest

- **Verkauf › Bestellungen**: Die Liste blendet abgebrochene Checkouts
  standardmäßig aus. Wähle im Filter **Bestellungen** den Eintrag **Abgebrochene
  Checkouts**. Die Bestellung trägt den Status **Checkout abgebrochen**.
- **Anmeldung** einer Veranstaltung: Die Anmeldeliste blendet nie bezahlte
  Anmeldungen aus, die ein Warenkorb beendet hat. Wähle im Filter **Bezahlvorgang**
  den Eintrag **Abgebrochene Checkouts**.
- **Meine Bestellungen** (Gäste): ein Link **Abgebrochene Checkouts anzeigen**,
  wenn es welche gibt.
- Statistiken zählen sie nicht als storniert; die Metriken zählen sie getrennt.

## Was Käufer:innen und Team nicht mehr bekommen

- **Käufer:innen**: keine Mail „Zahlung fehlgeschlagen“, keine „Anmeldung
  storniert“ für einen Warenkorb, der nie bezahlt wurde, keine Eingangsmail zur
  Anmeldung und keine Bestellbestätigung, bevor sie bei einem Zahlungsanbieter
  bezahlt haben. Nach der Zahlung kommen wie bisher die Anmeldebestätigung und
  die Rechnung. Überweisung, Rechnung, Vor-Ort-Zahlung und Freigabe-Flows ändern
  sich nicht.
- **Team**: keine dringende Mail und keine Meldung im Postfach pro Abbruch.
  Stattdessen gibt es um 8 Uhr (Zeitzone der Marke) eine Zusammenfassung: Anzahl,
  Summe, und Käufer:innen, die mindestens zweimal abgebrochen haben (oder
  mindestens dreimal zu bezahlen versucht haben) und danach nichts gekauft haben,
  mit einem Link auf die Liste. Ein Tag ohne Abbrüche bringt keine Mail.

## Typische Aufgaben

**Nachsehen, ob jemand Hilfe braucht** — Öffne die Zusammenfassung oder
**Verkauf › Bestellungen** mit dem Filter **Abgebrochene Checkouts**. Wer mehrfach
abgebrochen hat und nichts gekauft hat, hatte vielleicht ein Zahlungsproblem;
schreib die Person an, mit einem Hinweis auf eine andere Zahlungsart.

**Eine Zahlung buchen, die doch kam** — Öffne die abgebrochene Bestellung und
buche die Zahlung wie bei einer stornierten Bestellung ([Verkauf](commerce.md)).
Geld, das später doch eingeht, landet als nicht zugeordnete Zahlung und wird dir
gemeldet.

## Gut zu wissen

- **Nach 30 Tagen werden abgebrochene Checkouts gelöscht**: die Bestellung mit
  Positionen, Zahlungsversuchen und Warenkorb, dazu die nie bezahlte Anmeldung.
  Nichts wird gelöscht, wenn Geld eingegangen ist (auch unzugeordnet), eine
  Rechnung oder eine Gutschrift existiert oder die Anmeldung je bestätigt war.
  Die 30 Tage liegen über dem Zeitraum, in dem der Zahlungsabgleich noch beim
  Anbieter nachfragt.
- Nach dem Update auf 0.37.0 stellt die Technik einmal um: Bestellungen, die
  früher als storniert endeten und in Wahrheit Abbrüche waren, wechseln auf
  **Checkout abgebrochen**. Siehe [`docs/operations.md`](../../../operations.md).
- Wer nach einem Abbruch sofort neu kauft, hat zwei Bestellungen: die
  abgebrochene und die bezahlte. Nur die bezahlte zählt.

## Weiterlesen

- [Verkauf (commerce)](commerce.md), [Anmeldung (registration)](registration.md)
- [Benachrichtigungen und Bereitschaft](../09-benachrichtigungen-und-bereitschaft.md)
- Für Entwickler:innen: [`app-modules/commerce/SPEC.md`](../../../../app-modules/commerce/SPEC.md),
  [ADR-0094](../../../decisions/0094-an-abandoned-checkout-is-not-an-order.md)
