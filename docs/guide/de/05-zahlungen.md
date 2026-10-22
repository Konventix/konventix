# Zahlungen

Alles unter **Verkauf › Abrechnung** (`/admin/settlement-accounts`). Die
Abrechnung ist Betreiber-Sache: Brand-Rollen können sie nicht erhalten,
Brand-Teams sehen die Seite nicht.

Das Geld fließt direkt von der zahlenden Person auf ein Konto des Betreibers;
Konventix verwahrt nie Gelder. Eine Brand kann mehrere Zahlungsarten
gleichzeitig anbieten; der Checkout listet sie als eine Auswahl, in der die
Vorauswahl der Brand schon angekreuzt ist (Karte **Zahlung** auf der
Brand-Seite, [Brand einrichten](03-brand-einrichten.md#zahlung)). Die Person
bestätigt sie oder wählt eine andere und geht mit einem **Weiter** weiter.

> Ohne verbundene Zahlungsart kann niemand kostenpflichtige Anmeldungen oder
> Produkte kaufen. Kostenlose Anmeldungen funktionieren immer.

## Stripe (Karte, Apple Pay, Google Pay)

Die Instanz nutzt **ein** Stripe-Konto für alle Brands.

1. In Stripe einen Webhook-Endpunkt auf die URL anlegen, die die Konsole auf
   der Stripe-Karte anzeigt.
2. Auf der Stripe-Karte **Geheimer Schlüssel** und
   **Webhook-Signaturgeheimnis** eintragen, optional den **Veröffentlichbaren
   Schlüssel**.
3. Für jede Brand, die Stripe anbieten soll: **Anbieter verbinden** → Stripe →
   **Stripe aktivieren**.

Stripe erscheint an der Kasse erst, wenn Schlüssel *und*
Webhook-Signaturgeheimnis gesetzt sind. Optional setzt du je Brand ein
**Suffix der Kontoauszugsbeschreibung**, damit auf der Kartenabrechnung der
Name der Brand steht (Stripe erlaubt zusammen mit dem Präfix höchstens 22
Zeichen — etwa zehn bleiben für das Suffix).

Mit Test-Schlüsseln (`sk_test_…`) kannst du den ganzen Ablauf ohne echtes Geld
durchspielen.

## Weitere Anbieter

Über **Anbieter verbinden** stehen außerdem zur Wahl:

- **Mollie** (Mollie-API-Schlüssel) und **Unzer** (Unzer Private Key),
- **Überweisung** — die Bestellung bleibt offen, bis du den Zahlungseingang
  bestätigst,
- **Vor Ort** — Bezahlung an der Abendkasse.

Pro Anbieter kann eine Brand ein Live-Konto verbunden haben. Optional legst
du die **Beschriftung des Kassen-Buttons** fest.

Welche Brands noch gar keine Zahlungsart haben, zeigt auf der Kommandozeile
`php artisan commerce:brands-without-payment`.

Weiter mit [Rollen und Benutzer:innen](06-rollen-und-benutzer.md).
