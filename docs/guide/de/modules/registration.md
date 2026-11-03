# Anmeldung (registration)

Anmeldung regelt, wer sich unter welchen Bedingungen für eine Veranstaltung anmelden darf: als Gast, Crew-Mitglied, Sponsor:in oder Aussteller:in. Eine Anmeldung ist ein Vertrag mit einem Status, noch nicht das Ticket selbst; aus einer bestätigten Anmeldung entstehen die Tickets ([Einlass](admission.md)). Das Modul bestimmt auch, wie viele Plätze es gibt und wer auf die Warteliste kommt.

**Immer aktiv** — gehört zum Grundbestand jeder Brand und lässt sich nicht abschalten (siehe [Eine Brand einrichten](../03-brand-einrichten.md#module)).

## Wer damit arbeitet

- **Brand Admin** legt Anmeldearten, Teilnahmebedingungen und Kontingente an und darf auch Anmeldungen reduzieren.
- **Registration Desk** sieht Anmeldungen, nimmt sie an, prüft Erklärungen und exportiert; Anmeldearten bearbeitet die Rolle nicht.
- **Gäste** melden sich an (dafür brauchen sie ein Konto), sehen **Meine Anmeldungen** und nehmen Wartelistenangebote an.

## Wo du es findest

- **Anmeldung › Anmeldungen**, **Anmeldearten**, **Teilnahmebedingungen**, **Kontingente**.
- Öffentlich: das Angebot steht auf der Veranstaltungsseite (`/events/<slug>`), dazu **Wer kommt** (`/events/<slug>/attendees`), sofern die Veranstaltung die Liste erlaubt; für Gäste im Kontomenü **Meine Anmeldungen**.
- Blöcke für Seiten: **Ticketverkauf** und **Tickets für eine Veranstaltung**.

## Wichtige Begriffe

- **Anmeldeart** — das Angebot, z. B. „Sitzplatz“ oder „Crew“, beschrieben durch **Sichtbarkeit** (**Öffentlich**, **Nur per Link**, **Nur auf Einladung**), **Freigabe**, **Abrechnung** (**Kostenlos**, **Kostenpflichtig**, **Extern**) und **Bestätigungszeitpunkt** (**Beim Absenden**, **Bei Freigabe**, **Bei Zahlung**).
- **Kontingent** — ein gemeinsamer Vorrat an Plätzen, aus dem sich eine oder mehrere Anmeldearten bedienen (**Kapazität**, **Belegt**, **Frei**).
- **Berechtigungen** — wozu eine bestätigte Anmeldung berechtigt: **Einlass**, **Sitzplatz** oder **Ressourcenanspruch**. Ein **Reihenticket** ist eine Anmeldeart mit Sitzplatz-Berechtigung, die eine ganze Reihe bucht ([Ressourcen](resources.md)).
- **Teilnahmebedingung** — ein Satz, den Anmeldende als Pflicht-Checkbox bestätigen, z. B. zum Mindestalter. Je nach **Prüfung** fragt der Einlass zusätzlich nach einem Nachweis.
- **Warteliste** — ist ein Kontingent leer, stellen sich Anmeldungen an; wird ein Platz frei, bekommt die nächste Person ein Angebot, das 48 Stunden gilt.

## Typische Aufgaben

**Eine Anmeldeart anlegen**

1. **Anmeldung › Anmeldearten › Neue Anmeldeart**: Veranstaltung, Name und die Achsen wählen, **Anlegen**.
2. Auf der Seite der Anmeldeart **Preis** (**Nettobetrag**, **Steuerklasse**), **Zahlungsarten**, **Verkaufsfenster** (**Verkaufsstart**, **Verkaufsende**), **Berechtigungen** und **Kontingente** setzen, **Speichern**.

**Anmeldungen bearbeiten**

**Anmeldung › Anmeldungen**: nach **Status** filtern, Zeilen auswählen, oben **annehmen** mit der Anzahl der Zeilen. **CSV** exportiert die gefilterte Liste. Über die Zeilenaktionen **Reduzieren** nimmst du Einheiten zurück (Geld geht per Gutschrift zurück).

**Eine Erklärung prüfen**

Öffne die Anmeldung; bei **Teilnahmebedingungen** setzt du **Prüfen**, **Ablehnen** oder **Erlassen**.

## Gut zu wissen

- Sobald sich jemand unter einer Anmeldeart angemeldet hat, sind ihre Bedingungen festgeschrieben: Nur Name, Sichtbarkeit, Kontingente und die Liste der Teilnahmebedingungen bleiben änderbar, alles andere braucht eine neue Anmeldeart.
- Der Verkauf hängt am **Verkaufsfenster** der Anmeldeart, nicht am Status der Veranstaltung. Nach dem **Verkaufsende** verschwindet die Anmeldeart von der Veranstaltungsseite.
- Anmeldearten mit **Nur per Link** oder **Nur auf Einladung** erscheinen nicht auf der Veranstaltungsseite.
- „Teilnahmebedingung“ heißt hier die Erklärung für ermäßigte oder altersbeschränkte Tickets. AGB und Datenschutz sind **Richtlinien** ([Compliance](compliance.md)).
- **Vom Betreiber geprüft** blockiert nichts; eine blockierende Prüfung ist **Freigabe erforderlich**.
- Ein Reihenticket lässt sich weder reduzieren noch ergänzen, nur ganz stornieren.
- Eine Anmeldeart kann eigene Zahlungsarten und eine eigene **Vorausgewählte Zahlungsart** haben ([Zahlungen](../05-zahlungen.md)).

## Auf der Demo-Brand ausprobieren

- Öffne bei **Demo-LAN Vorverkauf** die **Anmeldearten**: **Early Bird** (Verkauf beendet), **Sitzplatz**, **10er Reihe** (Reihenticket mit zehn Tickets), **Besuch** (kostenlos), **Crew** (mit Freigabe), **Sponsor** (nur auf Einladung, Rechnung) und **Late Bird** (Verkauf noch nicht gestartet). Jede Anmeldeart zieht aus einem **Kontingent**: **Sitzplätze**, **10er Reihen**, **Tagesbesuch**, **Crew**, **Sponsoren** oder **Turnierplätze**. Eine **Teilnahmebedingung** verlangt die Bestätigung des Mindestalters (16 Jahre).
- Unter **Anmeldungen** liegen Crew-Anmeldungen, die auf deine Freigabe warten, daneben angenommene und eine abgelehnte.
- Bei **Demo-LAN Live** ist das Kontingent **Tagesbesuch** ausverkauft; für die Warteliste liegt ein Angebot bereit, das 48 Stunden ab dem Einspielen gilt.
- Als Anna oder David siehst du unter **Meine Anmeldungen**, wie die Gästeseite aussieht; als Frieda kannst du selbst eine Anmeldung durchspielen ([Demo-Brand und Testumgebung](../08-demo-brand-und-testumgebung.md)).
- Der **Veranstaltungs-Hero** der Startseite zeigt für **Demo-LAN Vorverkauf** den Auslastungsbalken. Bei **Demo-LAN Ankündigung** sind die Anmeldearten zu sehen, aber noch nicht im Verkauf.

## Weiterlesen

- [Veranstaltung](event.md), [Verkauf](commerce.md), [Einlass](admission.md), [Ressourcen](resources.md)
- [Abgebrochene Checkouts](abandoned-checkouts.md): was mit nie bezahlten Anmeldungen aus dem Warenkorb passiert
- [Zahlungen](../05-zahlungen.md), [Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)
- Für Entwickler:innen: [`app-modules/registration/SPEC.md`](../../../../app-modules/registration/SPEC.md); zum „Warum“ der Achsen [ADR-0005](../../../decisions/0005-registration-admission-separation.md), der Reihentickets [ADR-0090](../../../decisions/0090-row-tickets-book-a-whole-row.md), der Zahlungsarten [ADR-0091](../../../decisions/0091-payment-methods-per-ticket-type.md)
