# Compliance (compliance)

Compliance verwaltet die rechtlichen Pflichten rund um Daten und Texte: welche Richtlinien (AGB, Widerrufsbelehrung, Datenschutzerklärung, Hausordnung) in welcher Version gelten, wer wann zugestimmt hat, wie lange Daten aufbewahrt werden und wie Anfragen von Personen zu ihren Daten beantwortet werden. Das Modul erklärt die Funktionen, es ersetzt keine Rechtsberatung.

**Immer aktiv** — gehört zum Grundbestand jeder Brand und lässt sich nicht abschalten (siehe [Eine Brand einrichten](../03-brand-einrichten.md#module)).

## Wer damit arbeitet

- **Brand Admin** pflegt die Richtlinien der eigenen Brand und legt fest, wo ein Text gilt. Das Modul bringt keine eigene Standardrolle mit.
- **Operator Admin** pflegt Texte und Aufbewahrungsregeln für alle Brands und ist allein für **Datenanfragen** und das **Prüfprotokoll** zuständig.
- **Gäste** stimmen Richtlinien zu, sehen ihre Zustimmungen und stellen Datenanfragen.

## Wo du es findest

- **Compliance › Richtlinien**, **Datenanfragen**, **Prüfprotokoll**, **Aufbewahrung**.
- Öffentlich: jede Richtlinie unter `/policies/<slug>` und das Formular `/privacy/request`.
- Für Gäste: im Konto **Einstellungen › Datenschutz** (**Datenschutzeinstellungen**) und, wenn sich ein erforderlicher Text geändert hat, die Seite **Bevor du weitermachst**.

## Wichtige Begriffe

- **Richtlinie** und **Version** — ein Text mit einer Folge von Versionen; jede hat **Gültig ab**. Eine veröffentlichte Version ist festgeschrieben.
- **Erfordert ausdrückliche Zustimmung** — wer einer neuen Version noch nicht zugestimmt hat, wird gefragt, bevor es weitergeht.
- **Rechtsgrundlage** — „Einwilligung“ (jederzeit widerrufbar), „Vertrag“ oder „Berechtigtes Interesse“ (hier ist ein Widerruf nur ein Antrag).
- **Rolle an der Kasse** — die Kasse fragt nur nach zwei Texten, den AGB (`terms`) und der Widerrufsbelehrung (`withdrawal`).
- **Wo dieser Text gilt** — Zuordnung zu einer Veranstaltung, Anmeldeart, einem Zahlungsanbieter oder einer Teilnahmebedingung; ohne Zuordnung gilt der Text überall, wo die Brand verkauft.
- **Datenanfrage** — Auskunft, Löschung oder Berichtigung einer Person, mit **Frist**.

## Typische Aufgaben

**Eine neue Version veröffentlichen**

**Compliance › Richtlinien**, Richtlinie öffnen, **Neue Entwurfsversion**, Text und **Gültig ab** setzen, **Entwurf speichern**, dann **Diese Version veröffentlichen**. Die Schritte stehen ausführlich in [Rechtstexte und Datenschutz](../07-rechtstexte-und-datenschutz.md).

**Einen Text einer Veranstaltung zuordnen**

Auf der Seite der Richtlinie die Karte **Wo dieser Text gilt** öffnen und die Veranstaltung, Anmeldeart oder den Zahlungsanbieter wählen.

**Eine Datenanfrage bearbeiten** (nur Operator Admin)

**Compliance › Datenanfragen**, Anfrage öffnen. Du siehst, welche Module geantwortet haben (**Antworten der Module**), und kannst **Verteilung erneut auslösen**, **Anfrage ablehnen**, **Widerruf annehmen** oder das Exportarchiv herunterladen.

## Gut zu wissen

- Texte des Betreibers gelten für alle Brands, solange eine Brand unter demselben Slug keinen eigenen veröffentlicht; die Brand kann sie nur lesen.
- Eine neue Version einer erforderlichen Richtlinie fragt alle erneut: nutze sie nicht für Tippfehler.
- Datenanfragen haben eine gesetzliche Frist (30 Tage); eine Anfrage über das Formular beginnt erst, wenn die Person ihren Bestätigungslink geöffnet hat (24 Stunden gültig). Eine Löschung anonymisiert Datensätze, gesetzlich aufbewahrte Unterlagen wie Rechnungen bleiben ohne Personenbezug erhalten.
- **Aufbewahrung** wirkt nur für Datenkategorien, die ein Modul umsetzt, etwa das Prüfprotokoll, das Zustellprotokoll der Nachrichten und die Erklärungen zu Teilnahmebedingungen. **Frist beginnt** mit dem **Alter des jeweiligen Datensatzes** oder dem **Ende der Veranstaltung**.
- Nicht verwechseln: **Anmeldung › Teilnahmebedingungen** sind Erklärungen für ermäßigte oder altersbeschränkte Tickets ([Anmeldung](registration.md)), keine Richtlinien.
- Verlinke in der Datenschutzerklärung das Formular `/privacy/request`.

## Auf der Demo-Brand ausprobieren

- **Compliance › Richtlinien** der Demo-Brand: **Teilnahmebedingungen** (die AGB der Brand, in drei Versionen: die erste abgelöst, die zweite gültig, die dritte ein Entwurf), **Datenschutzerklärung**, **Hausordnung** und **Foto- und Videoeinwilligung**. Hausordnung und Fotoeinwilligung sind an Veranstaltungen gebunden (**Wo dieser Text gilt**). Die Teilnahmebedingungen haben die Rechtsgrundlage „Vertrag“: Ein Widerruf ist dort nur ein Antrag, den der Betreiber genehmigt, und wer der gültigen Version noch nicht zugestimmt hat, sieht beim Anmelden die Seite **Bevor du weitermachst**. Die Texte sind Beispieltexte, keine Rechtsberatung.
- Es gibt 105 Zustimmungen. Widerrufe liegen auf beiden Wegen vor: bei der Fotoeinwilligung sofort wirksam, bei den Teilnahmebedingungen als Antrag, einer offen und einer genehmigt.
- Als Anna: **Einstellungen › Datenschutz** zeigt die Zustimmungen des Kontos mit Version und Datum.
- Als **Operator Admin**: **Datenanfragen** enthält Annas Datenexport (erledigt), Emils Export (abgelehnt), Bens Export, eine Löschung und eine Berichtigung (alle noch offen); öffne eine und sieh dir die Antworten der Module an. Eine abgeschlossene Löschung gibt es bewusst nicht. Unter **Aufbewahrung** stehen die Regeln, auch eine ausgeschaltete.
- Das Formular `/privacy/request` braucht kein Konto. Die Bestätigungsmail geht an die angegebene Adresse; nimm eine eigene, denn die Demo-Adressen empfangen nichts.

## Weiterlesen

- [Rechtstexte und Datenschutz](../07-rechtstexte-und-datenschutz.md), [Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)
- [Anmeldung](registration.md), [Verkauf](commerce.md), [Identität](identity.md)
- Für Entwickler:innen: [`app-modules/compliance/SPEC.md`](../../../../app-modules/compliance/SPEC.md); zum „Warum“ der Zuordnung [ADR-0066](../../../decisions/0066-policies-bind-to-what-they-govern.md)
