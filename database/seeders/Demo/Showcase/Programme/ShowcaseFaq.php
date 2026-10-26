<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Programme;

use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Konventix\Faq\Actions\CreateFaqCategory;
use Konventix\Faq\Actions\CreateFaqEntry;
use Konventix\Faq\Data\FaqCategoryInput;
use Konventix\Faq\Data\FaqEntryInput;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;

/**
 * The demo brand's help page (`/help`): four published categories with the
 * questions a newcomer asks, plus the three states STORY.md names beside the
 * ordinary published question: a draft question, a question for signed-in
 * members only, and an answer that carries a picture from the media library
 * (`![alt](media:<ulid>)`, D-FAQ-06). A fifth category is still a draft and
 * so stays off the page.
 *
 * Written through `CreateFaqCategory` / `CreateFaqEntry` as
 * `faq:showcase-seed`. Found by slug and left alone when present, so a
 * re-run never overwrites what an operator edited; a slug is unique across
 * categories and questions of the brand, which is why every one is spelled
 * out.
 */
final class ShowcaseFaq
{
    /**
     * @var list<array{slug: string, title: string, description: string|null, published: bool, entries: list<array{slug: string, question: string, answer: string, visibility: string, published: bool, image?: bool}>}>
     */
    private const array CATEGORIES = [
        [
            'slug' => 'tickets-und-anmeldung',
            'title' => 'Tickets und Anmeldung',
            'description' => 'Welche Tickets es gibt, was sie kosten und wie du bezahlst.',
            'published' => true,
            'entries' => [
                [
                    'slug' => 'welche-tickets-gibt-es',
                    'question' => 'Welche Tickets gibt es?',
                    'answer' => "Bei der Demo-LAN gibt es fünf Ticketarten:\n\n- **Sitzplatz**: ein fester Platz in der Halle für das ganze Wochenende.\n- **10er Reihe**: eine ganze Reihe mit zehn Plätzen für Clans, zehn Tickets auf einer Bestellung.\n- **Besuch**: ein Tagesticket ohne Sitzplatz, kostenlos.\n- **Crew**: für Helferinnen und Helfer, wird von der Orga bestätigt.\n- **Sponsor**: nur mit Einladung, gegen Rechnung.\n\nWelche Arten gerade im Verkauf sind, siehst du auf der Seite der Veranstaltung.",
                    'visibility' => 'public',
                    'published' => true,
                ],
                [
                    'slug' => 'was-ist-die-10er-reihe',
                    'question' => 'Was ist die 10er Reihe?',
                    'answer' => "Die 10er Reihe ist ein Gruppenticket für **eine komplette Reihe mit zehn Plätzen**. Eine Person kauft, gibt der Reihe einen Namen und weist die Plätze den Mitspielenden zu. Wer noch keinen Namen hat, bekommt einen Einladungslink.\n\nEine Reihe sind immer zehn Tickets, eine Mindestzahl an Personen gibt es nicht: Plätze, für die noch niemand feststeht, bleiben offen, bis du sie vergibst. Die Reihe bleibt zusammen, auch wenn einzelne Plätze später anders vergeben werden.",
                    'visibility' => 'public',
                    'published' => true,
                ],
                [
                    'slug' => 'kann-ich-mein-ticket-weitergeben',
                    'question' => 'Kann ich mein Ticket weitergeben?',
                    'answer' => "Ja, solange die Veranstaltung noch nicht abgeschlossen ist. Du trägst die neue Person als Ticketinhaberin oder Ticketinhaber ein, sie bekommt eine Einladung und bestätigt mit ihrem Konto.\n\nNach dem Ende der Veranstaltung sind Tickets und Sitzplätze gesperrt.",
                    'visibility' => 'public',
                    'published' => true,
                ],
                [
                    'slug' => 'wie-bezahle-ich-per-ueberweisung',
                    'question' => 'Wie bezahle ich per Überweisung?',
                    'answer' => "Wähle beim Kauf **Überweisung**. Du bekommst Empfänger, IBAN und einen Verwendungszweck mit deiner Bestellnummer. Sobald das Geld eingegangen ist, wird die Bestellung bezahlt und dein Ticket gültig.\n\nWenn die Zahlung ausbleibt, erinnern wir dich per E-Mail. Nach mehreren Mahnstufen wird die Bestellung storniert.",
                    'visibility' => 'public',
                    'published' => true,
                ],
                [
                    'slug' => 'gutscheine-und-aktionen',
                    'question' => 'Gibt es Gutscheine und Aktionen?',
                    'answer' => 'Dieser Eintrag ist noch ein Entwurf: Die Orga klärt gerade, welche Aktionen es zur nächsten Demo-LAN geben soll.',
                    'visibility' => 'public',
                    'published' => false,
                ],
            ],
        ],
        [
            'slug' => 'anreise-und-vor-ort',
            'title' => 'Anreise und vor Ort',
            'description' => 'Halle finden, parken, mitbringen und barrierefrei ankommen.',
            'published' => true,
            'entries' => [
                [
                    'slug' => 'wie-finde-ich-die-halle',
                    'question' => 'Wie finde ich die Halle?',
                    'answer' => "Die Demo-LAN findet in der **Demo-Halle** am Hafen in Stralsund statt (Hafenstraße 12). Vom Bahnhof fahren die Busse 1 und 2 bis „Hafen“, von dort sind es fünf Minuten zu Fuß.\n\n![Die Demo-Halle am Hafen von innen](media:{hero})\n\nDer Einlass ist am Haupttor. Aufbau und Anlieferung laufen über die Rampe an der Rückseite.",
                    'visibility' => 'public',
                    'published' => true,
                    'image' => true,
                ],
                [
                    'slug' => 'wo-kann-ich-parken',
                    'question' => 'Wo kann ich parken?',
                    'answer' => "Direkt an der Halle gibt es einen **kostenlosen Parkplatz**. Er öffnet zwei Stunden vor dem Einlass und ist am Wochenende oft schnell voll. Wer mit mehreren Personen kommt, fährt am besten zusammen.\n\nZum Ausladen kannst du kurz an der Rampe halten.",
                    'visibility' => 'public',
                    'published' => true,
                ],
                [
                    'slug' => 'was-muss-ich-mitbringen',
                    'question' => 'Was muss ich mitbringen?',
                    'answer' => "- dein Ticket (auf dem Handy reicht)\n- einen Ausweis, wenn für die Veranstaltung ein Mindestalter gilt\n- Rechner, Monitor, Maus, Tastatur und Netzwerkkabel\n- eine Mehrfachsteckdose\n\nTische, Strom und Netzwerk stellen wir.",
                    'visibility' => 'public',
                    'published' => true,
                ],
                [
                    'slug' => 'gibt-es-barrierefreie-plaetze',
                    'question' => 'Gibt es barrierefreie Plätze?',
                    'answer' => 'Ja. Im Sitzplan sind **barrierefreie Plätze** markiert. Sie liegen nahe am Eingang und haben mehr Platz. Schreib uns über das Hilfe-Formular, wenn du etwas Bestimmtes brauchst, wir melden uns vor der Veranstaltung.',
                    'visibility' => 'public',
                    'published' => true,
                ],
            ],
        ],
        [
            'slug' => 'turniere',
            'title' => 'Turniere',
            'description' => 'Anmeldung, Ablauf und Ergebnisse.',
            'published' => true,
            'entries' => [
                [
                    'slug' => 'wie-melde-ich-mich-fuer-ein-turnier-an',
                    'question' => 'Wie melde ich mich für ein Turnier an?',
                    'answer' => "Öffne die Seite **Turniere** der Veranstaltung und wähle das Turnier. Bei Teamturnieren legst du ein Team an oder trittst mit einem Einladungscode bei.\n\nFür manche Turniere brauchst du ein Ticket mit deinem Namen, bevor du dich eintragen kannst. Das steht im Turnier.",
                    'visibility' => 'public',
                    'published' => true,
                ],
                [
                    'slug' => 'wie-melde-ich-ein-spielergebnis',
                    'question' => 'Wie melde ich ein Spielergebnis?',
                    'answer' => "Nach deinem Spiel öffnest du die Spielseite unter **Meine Turniere** und trägst das Ergebnis ein. Die Gegenseite bestätigt es. Stimmen die Angaben nicht überein, entscheidet die Turnierleitung.\n\nDie Spielseite siehst du nur, wenn du angemeldet bist.",
                    'visibility' => 'members',
                    'published' => true,
                ],
            ],
        ],
        [
            'slug' => 'hinweise-fuer-die-crew',
            'title' => 'Hinweise für die Crew',
            'description' => 'Noch in Arbeit, deshalb nicht öffentlich.',
            'published' => false,
            'entries' => [
                [
                    'slug' => 'wie-uebernehme-ich-eine-schicht',
                    'question' => 'Wie übernehme ich eine Schicht?',
                    'answer' => 'Schichten übernimmst du in der Personalplanung. Die Anleitung dazu schreiben wir noch.',
                    'visibility' => 'public',
                    'published' => true,
                ],
            ],
        ],
    ];

    /**
     * Creates what is missing; returns the number of rows it created.
     */
    public function seed(ShowcaseContext $context): int
    {
        $created = 0;
        $brandId = (string) $context->brand()->getKey();
        $heroId = (string) ($context->media()['hero'] ?? null)?->getKey();

        foreach (self::CATEGORIES as $definition) {
            $category = FaqCategory::query()->firstWhere('slug', $definition['slug']);

            if ($category === null) {
                /** @var FaqCategory $category */
                $category = $context->as('faq')->dispatch(CreateFaqCategory::class, $brandId, new FaqCategoryInput(
                    title: $definition['title'],
                    slug: $definition['slug'],
                    description: $definition['description'],
                    published: $definition['published'],
                ));
                $created++;
            }

            foreach ($definition['entries'] as $entry) {
                if (FaqEntry::query()->where('slug', $entry['slug'])->exists()) {
                    continue;
                }

                // The picture lives in the brand's media library; without it
                // (the foundation always seeds one) the answer keeps its text.
                $answer = ($entry['image'] ?? false) && $heroId === ''
                    ? (string) preg_replace('/!\[[^\]]*\]\(media:\{hero\}\)\n*/', '', $entry['answer'])
                    : str_replace('{hero}', $heroId, $entry['answer']);

                $context->as('faq')->dispatch(CreateFaqEntry::class, $category, new FaqEntryInput(
                    question: $entry['question'],
                    slug: $entry['slug'],
                    answer: $answer,
                    visibility: $entry['visibility'],
                    published: $entry['published'],
                ));
                $created++;
            }
        }

        return $created;
    }
}
