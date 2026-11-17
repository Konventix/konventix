# Screenreader-Durchlauf der öffentlichen Seiten (Stand 2026-11-17, Issue #19)

Der Durchlauf besteht aus zwei Teilen: dem automatischen, der hier beschrieben ist, und dem
manuellen mit NVDA oder VoiceOver (Checkliste unten). Der automatische Teil soll dafür sorgen,
dass die Person am Screenreader nur noch findet, was eine Maschine nicht prüfen kann.

## Was der automatische Teil abdeckt

`tests/Browser/PublicPagesAccessibilityTest.php` öffnet die Seiten im echten Browser (Marke
`sxlan`, Demo-Seed) und lässt axe-core über jede laufen. Serious und critical lassen den Test
fehlschlagen; moderate und minor werden nicht geprüft (mit `A11Y_REPORT=/pfad/datei.json`
schreibt der Test alle Funde als JSON).

- Gast: Startseite, Events, Event, Shop, Produkt, Hilfe, News, Anmelden, Registrieren,
  Passwort vergessen.
- Mitglied: Registrierung für ein Event, Warenkorb, Bestellungen, Registrierungen, Tickets,
  Sitzplatz/Reihe wechseln, Einstellungen (Profil, Sicherheit), Benachrichtigungen,
  Support-Anfragen.
- Kasse bis zum Zahlungsschritt (ohne zu zahlen): Bezahlen Schritt 1 und 2, Warenkorb Schritt 2,
  Pflicht-Einwilligung.
- Zusätzlich je Seite: genau eine `h1`, genau ein `main`, Skip-Link als erster Tabstopp
  (wo es eine Navigation gibt), nicht leerer und je Seite eindeutiger Titel, keine Buttons oder
  Links ohne Namen.
- Formularfehler: ein falsches Login muss das Feld mit `aria-invalid` und einer über
  `aria-describedby` verknüpften Meldung (oder einer Live-Region) melden.

## Was behoben wurde

| Befund (axe) | Seiten | Behebung |
|---|---|---|
| `color-contrast`: Umgebungs-Ribbon (dev/staging, Release-Zeile) | alle Seiten außerhalb Produktion | Transparenz entfernt |
| `color-contrast`: Altersmarke "16+" im Shop und andere Warn-Badges | Shop, Bestellungen, Registrierungen, Sitzplatz | `text-warning` statt `text-warning-contrast` auf getönter Fläche (`-contrast` gilt nur für volle Fläche) |
| `color-contrast`: Warn-Ton 4,28:1 auf Tönung | Support-Anfragen, Badges | `--warning` hell von 34 % auf 31 % Helligkeit (4,95:1), auch in `TokenCatalog` |
| `color-contrast`: Ankündigungs-Banner, Teaser in `text-text-muted` auf roter Tönung (3,99:1) | alle Seiten mit aktiver Ankündigung (Kasse) | `text-text` |
| `tabindex` größer 0 | Anmelden, Registrieren | positive Tabindizes entfernt, es gilt die DOM-Reihenfolge |

Zusätzlich gleiche Ursache, nicht von axe erreicht (Dialoge): `text-warning-contrast` auf heller
Fläche in `RowMoveDialog`, `PlaceClaimDialog`, `RowTicketsPanel`, `EmbeddedPlanView`, `Pick`.

Anzahl serious-Funde vorher / nachher: Gast-Seiten je 1 (Ribbon), Shop 2, Anmelden 9,
Registrieren 12; Mitglieds-Seiten je 1 (Support 2). Nachher 0 auf allen geprüften Seiten.

## Verbleibende Funde

- Die Kassen-Seiten laufen je als eigener Test (ein zweiter gefahrener Schritt im selben Test lief in ein Timeout; Ursache war das vorherige Nachschlagen der Seiten-Ziele, nicht die Seite).

- moderate `heading-order` auf Bestellung (`commerce.mine.show`): eine `h3` ohne `h2` davor.
- Auth-Seiten (Anmelden, Registrieren, Passwort vergessen) haben keinen Skip-Link und kein
  `id="main-content"`; kurze Seiten, daher nicht kritisch.
- Admin-Konsole (nicht im Umfang): `text-warning-contrast` auf getönter Fläche in
  `PickupOrderRow`, `PickupOrderPanel`, `admin/pickups/Index`.
- Nicht automatisch erreicht: geöffnete Dialoge, Sitzplan-Karte, Cookie-/Consent-Banner,
  Support-Widget, Zahlungsseite des Anbieters.

## Checkliste für den manuellen Durchlauf (NVDA oder VoiceOver, 30-45 Minuten)

Vorab: Staging, Marke SXLAN, einmal als Gast und einmal als Mitglied mit Ticket und Bestellung.
Je Seite: Seitentitel wird beim Wechsel angesagt, Überschriftenliste (H) ist sinnvoll,
Landmarken-Liste (D bzw. Rotor) zeigt Banner, Navigation, Hauptbereich, Fußbereich.

1. Startseite und Event: Reihenfolge der Überschriften, Bilder mit sinnvollem Alternativtext
   oder stumm, Countdown wird nicht ständig vorgelesen, Links sind außerhalb des Satzes
   verständlich ("Mehr" allein genügt nicht).
2. Registrierung (Anmelden, Konto erstellen): Feldbezeichnung wird beim Fokus gelesen, Pflichtfelder
   angesagt, falsche Eingabe: Fehler wird sofort angesagt und der Fokus geht ins Feld; Passwort
   anzeigen/verbergen hat einen Namen; Bot-Schutz (Altcha) ist bedienbar.
3. Shop: Produktkarten als Liste, Preis und Altersmarke werden vorgelesen ("ab 16 Jahren"),
   "In den Warenkorb" meldet den Erfolg, der Warenkorb-Zähler in der Leiste ist verständlich.
4. Checkout: Schritte werden als Schritte erkannt ("Schritt 1 von 2"), Zahlart-Auswahl als
   Radiogruppe mit Gruppennamen, Zusammenfassung vor der Bestätigung, Einwilligungs-Häkchen
   mit vollem Text, Fehler bei fehlender Einwilligung wird angesagt.
5. Sitzplatzwahl: Der Plan ist per Tastatur und mit der Liste bedienbar ("Barrierefreiheit"-Schalter),
   Reihen werden mit Freiplätzen angesagt, Auswahl und Bestätigung werden angesagt, Dialoge
   fangen den Fokus und geben ihn beim Schließen zurück.
6. Konto: Bestellungen und Tickets als Tabellen oder Listen mit Spaltenüberschriften, Status-Badges
   ("bezahlt", "offen") werden vorgelesen, Einstellungen: Zwei-Faktor und Passkeys bedienbar.
7. Cookie-/Einwilligungs-Hinweis und Support-Widget: erscheinen ohne Fokus zu stehlen, sind per
   Tastatur erreichbar und schließbar, ihr Inhalt wird beim Öffnen angesagt, Fokus kehrt zurück.

Befunde als Issues anlegen (Titel mit Seite und Symptom), Ergebnis hier unter "Verbleibende
Funde" nachtragen.
