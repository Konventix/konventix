# Module im Überblick

Konventix besteht aus 21 Modulen. Jedes Modul hat hier eine kurze Einführung für Organisator:innen: wofür es da ist, wer damit arbeitet, wo du es findest, die wichtigsten Begriffe, zwei bis vier Alltagsaufgaben und was Leute gern stolpern lässt. Am Ende jeder Seite steht, was du auf der Demo-Brand **Konventix Demo** ausprobieren kannst. Dort gibt es je Phase eine Veranstaltung (vom Entwurf bis zum Archiv) und Demo-Konten für Gäste, Helfer:innen und Einlass. Zugang, Konten, Veranstaltungen und Übungen beschreibt [Demo-Brand und Testumgebung](../08-demo-brand-und-testumgebung.md).

Die Gliederung folgt der [Modulübersicht](../../../architecture/module-map.md). Ob ein Modul immer aktiv ist oder pro Brand zugeschaltet wird, steht auf jeder Seite; geschaltet wird unter **Plattform › Brands** ([Eine Brand einrichten](../03-brand-einrichten.md#module)).

## Kernel — immer aktiv

| Modul | wofür |
| --- | --- |
| [Plattform (platform)](platform.md) | Brands und Hostnamen, Seiten, Menü, Fußzeile, Design, Medien, Live-Hub |
| [Identität (identity)](identity.md) | Konten, Login, Profil, Sperren und Zusammenführen von Konten |
| [Veranstaltung (event)](event.md) | Veranstaltungen mit Lebenslauf, Veranstaltungsorte, öffentliche Seiten |
| [Compliance (compliance)](compliance.md) | Richtlinien und Zustimmungen, Datenanfragen, Aufbewahrung, Prüfprotokoll |
| [Nachrichten (messaging)](messaging.md) | Mails und Benachrichtigungen, Vorlagen, Zustellprotokoll, Sperrliste |
| [Support (support)](support.md) | Support-Anfragen von Gästen und ihre Bearbeitung |

## Core — immer aktiv

| Modul | wofür |
| --- | --- |
| [Anmeldung (registration)](registration.md) | Anmeldearten, Kontingente, Warteliste, Teilnahmebedingungen |
| [Einlass (admission)](admission.md) | Tickets und ihre Weitergabe, Check-in am Eingang, Teilnehmendenliste |
| [Verkauf (commerce)](commerce.md) | Bestellungen, Zahlungen, Rabatte, Shop und Abholung, Kasse |
| [Inhalte (content)](content.md) | News und Ankündigungen |

## Zuschaltbar — pro Brand

| Modul | wofür |
| --- | --- |
| [Personalplanung (staffing)](staffing.md) | Helfende, Teams und Schichten |
| [Ressourcen (resources)](resources.md) | alles Begrenzte, das gebucht wird: Sitzplätze, Hallenplan, Sitzpläne |
| [Wettbewerb (competition)](competition.md) | Turniere und Wettbewerbe mit Anmeldung, Brackets und Ergebnissen |
| [Spielbetrieb (game-ops)](game-ops.md) | Technik hinter den Matches, z. B. Spielserver |
| [Agenda (agenda)](agenda.md) | das veröffentlichte Programm einer Veranstaltung |
| [Community (community)](community.md) | Austausch der Teilnehmenden: Chat, Shoutbox, Profile |
| [Sponsoring (sponsoring)](sponsoring.md) | Sponsor:innen und wo sie gezeigt werden |
| [Galerie (gallery)](gallery.md) | Fotogalerien |
| [FAQ (faq)](faq.md) | Hilfe-Seiten mit Fragen und Kategorien |
| [Newsletter (newsletter)](newsletter.md) | Mailing-Listen mit Opt-in; noch in Vorbereitung, der Schalter hat derzeit keine Funktion |
| [Erweiterungen (extensibility)](extensibility.md) | Zugriff für externe Programme über die Token-API |

## Querschnittsthemen

| Thema | wofür |
| --- | --- |
| [Abgebrochene Checkouts](abandoned-checkouts.md) | was ein abgebrochener Bezahlvorgang ist, wo du ihn findest und warum es dazu keine Mails mehr gibt (Verkauf und Anmeldung) |
| [Badges am Einlass](../10-badges-am-einlass.md) | vorgedrucktes A6 und Etikett auf Abruf, Etikettenstationen, Spuren, Nachdrucke, Verbinden (Einlass und Community) |
| [Benachrichtigungen und Bereitschaft](../09-benachrichtigungen-und-bereitschaft.md) | Ketten, Stufen, Quittieren und Bereitschaftsplan für Betriebsmeldungen (Nachrichten, nur Betreiber) |

## Welche Rolle sieht was

Die Menüs der Konsole richten sich nach den Rollen der angemeldeten Person und nach den Modulen, die die gewählte Brand eingeschaltet hat. Was nur der Betreiber sieht (Brands, Module, Benutzer:innen, Rollen, Abrechnung, Datenanfragen, Prüfprotokoll), und welche Standardrolle wofür gedacht ist, steht in [Rollen und Benutzer:innen](../06-rollen-und-benutzer.md). Auf der Demo-Brand haben alle Organisator:innen **Brand Admin**, einige zusätzlich **Operator Admin**; fehlt dir ein Menüpunkt, den eine Seite nennt, liegt es meist an der Rolle.
