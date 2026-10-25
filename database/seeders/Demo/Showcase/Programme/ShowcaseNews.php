<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Programme;

use Carbon\CarbonImmutable;
use Closure;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Konventix\Content\Actions\ArchiveEntry;
use Konventix\Content\Actions\CreateEntry;
use Konventix\Content\Actions\PublishEntry;
use Konventix\Content\Actions\UnpublishEntry;
use Konventix\Content\Data\ContentEntryData;
use Konventix\Content\Enums\Audience;
use Konventix\Content\Enums\ContentType;
use Konventix\Content\Enums\NotificationAudience;
use Konventix\Content\Enums\Urgency;
use Konventix\Content\Models\ContentEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Enums\ReportReason;

/**
 * The brand's newsroom, one stage at a time (Content, STORY.md "What each
 * event shows"): the news and announcements that belong to an event's
 * moment in its life.
 *
 * - Ankündigung: a "Save the Date" teaser.
 * - Vorverkauf: "Vorverkauf gestartet" with a comment thread (replies, a spam
 *   comment removed, a self-promotion comment reported), a post scheduled for
 *   later, a post for signed-in members, and one that was published and then
 *   withdrawn.
 * - Live: a welcome post and an **urgent announcement for the admitted**
 *   (notification audience `admitted`: Messaging fans it out to the people
 *   who hold an assigned ticket, urgent bypasses digests).
 * - Rückblick: the after-show report with its comment thread.
 * - Archiv: three posts, two of them archived.
 * - Planung: a draft nobody released.
 * - Turniertag (abgesagt): the sign-up post and the **cancellation
 *   announcement to the registered**, published while the event is still
 *   open so the registered audience is not yet empty.
 *
 * Every write is a Content or Platform Action as `content:showcase-seed` /
 * `platform:showcase-seed`; the editorial voice is the oldest member's
 * account (`Lukas Müller`), who is also the named moderator. Slugs of the
 * live edition carry its start date, because a later run adds a new edition
 * and a slug is unique per brand.
 */
final class ShowcaseNews
{
    public function __construct(private readonly ShowcaseComments $comments) {}

    public function catalogue(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        match ($showcase->stage) {
            ShowcaseStage::Announced => $this->announced($context, $showcase),
            ShowcaseStage::Presale => $this->presale($context, $showcase),
            ShowcaseStage::Concluded => $this->entry($context, $showcase, 'rueckblick-programm-steht', 'Das Programm der Demo-LAN Rückblick steht', 'Drei Tage Turniere, Workshops und Bühnenprogramm. Hier ist der Überblick.', "Das Programm für die Demo-LAN Rückblick ist fertig.\n\nAm ersten Tag eröffnen wir die Halle, am zweiten laufen die Turniere, und am dritten gibt es die Siegerehrung. Dazwischen bieten wir einen Workshop zu Kabelmanagement und Netzwerk-Grundlagen an.\n\nDas ganze Programm findet ihr auf der Seite der Veranstaltung."),
            ShowcaseStage::Archived => $this->entry($context, $showcase, 'archiv-anmeldung-offen', 'Anmeldung zur Demo-LAN Archiv ist offen', 'Sitzplätze und Besuchertickets gibt es ab sofort.', "Die Anmeldung zur Demo-LAN Archiv ist offen.\n\nWer einen festen Platz möchte, sollte sich beeilen: Die ersten Reihen sind erfahrungsgemäß schnell weg. Besuchertickets für einen Tag gibt es kostenlos."),
            ShowcaseStage::Planning => $this->entry($context, $showcase, 'planung-ideensammlung', 'Ideensammlung für die nächste Demo-LAN', 'Was wünscht ihr euch? Noch ein Entwurf der Orga.', "Entwurf, noch nicht veröffentlicht.\n\nIdeen bisher: ein Retro-Turnier, ein Workshop zu Streaming, mehr Platz für Brettspiele, eine längere Nachtruhezone.", publish: false),
            ShowcaseStage::Cancelled => $this->entry($context, $showcase, 'turniertag-anmeldung-offen', 'Turniertag in Greifswald: Die Anmeldung ist offen', 'Ein Tag, mehrere Turniere, die Turnhalle in Greifswald.', "Am {$this->date($showcase->startsAt())} laden wir zum Demo-Turniertag in die Turnhalle nach Greifswald ein.\n\nEs gibt einen Tag lang Turniere, Verpflegung am Kiosk und am Abend die Siegerehrung. Tickets findet ihr auf der Seite der Veranstaltung."),
            default => null,
        };
    }

    public function live(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        match ($showcase->stage) {
            ShowcaseStage::Live => $this->live1($context, $showcase),
            ShowcaseStage::Archived => $this->entry($context, $showcase, 'archiv-ergebnisse-tag-eins', 'Ergebnisse vom ersten Tag', 'Wer vorne liegt und was als Nächstes kommt.', "Der erste Tag ist geschafft.\n\nDie Gruppenphasen sind durch, morgen geht es in die K.-o.-Runden. Die Tabellen hängen an der Turnierleitung, die Ergebnisse stehen auch auf der Turnierseite."),
            ShowcaseStage::Cancelled => $this->cancellation($context, $showcase),
            default => null,
        };
    }

    public function aftermath(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        match ($showcase->stage) {
            ShowcaseStage::Concluded => $this->afterShow($context, $showcase),
            ShowcaseStage::Archived => $this->archive($context, $showcase),
            default => null,
        };
    }

    private function announced(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        $this->entry(
            $context,
            $showcase,
            'save-the-date-demo-lan-ankuendigung',
            'Save the Date: Die nächste Demo-LAN',
            'Der Termin steht und die Ticketarten sind schon zu sehen. Der Verkauf startet später.',
            "Die Demo-LAN Ankündigung findet vom {$this->date($showcase->startsAt())} bis {$this->date($showcase->endsAt())} in der Demo-Halle in Stralsund statt.\n\nDie Ticketarten sind schon sichtbar, damit ihr planen könnt. Kaufen könnt ihr noch nichts: Der Vorverkauf startet, sobald der Sitzplan fertig ist.\n\nDer CS2 5on5 Cup steht schon fest. Interesse zeigen und Teams anmelden könnt ihr, sobald ihr ein Ticket habt; die Anmeldung öffnet acht Wochen vor der LAN.",
        );
    }

    private function presale(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        $now = $context->clock()->realNow();

        $launch = $this->entry(
            $context,
            $showcase,
            'vorverkauf-gestartet',
            'Vorverkauf gestartet: Sitzplätze, Besuch und die 10er Reihe',
            'Ab sofort gibt es Tickets für die Demo-LAN Vorverkauf. Early Bird ist vorbei, Sitzplatz und 10er Reihe sind im Verkauf.',
            "Der Vorverkauf für die Demo-LAN Vorverkauf ({$this->date($showcase->startsAt())} bis {$this->date($showcase->endsAt())}) läuft.\n\nDas gibt es:\n- Sitzplatz für 35 Euro\n- 10er Reihe für 290 Euro: eine ganze Reihe mit zehn Plätzen für euren Clan\n- Besuch: kostenlos, ohne Sitzplatz\n\nDen Early-Bird-Preis gibt es nicht mehr. Wer nicht mit Karte zahlen möchte, überweist.\n\nFragen? Schreibt sie in die Kommentare oder schaut in die Hilfe.",
            commentsEnabled: true,
        );

        if ($launch !== null) {
            $this->launchThread($context, $launch);
        }

        $this->entry(
            $context,
            $showcase,
            'rocket-league-2on2-anmeldung-startet',
            'Rocket League 2on2: Die Anmeldung startet bald',
            'Zwei gegen zwei, Rocket League, Gruppenphase und Finale.',
            "Bald ist es so weit: Die Anmeldung zum Rocket-League-Turnier 2on2 öffnet.\n\nGespielt wird in Zweierteams, erst in Gruppen, dann im Finale. Wer Interesse hat, kann sich schon jetzt auf der Turnierseite vormerken.",
            // 18:00 on the event's clock, handed over as an instant in the
            // application's zone: an Action stores the wall time it is given.
            publishAt: $now->setTimezone(ShowcaseStage::TIMEZONE)->addDays(9)->setTime(18, 0)->setTimezone((string) config('app.timezone', 'UTC')),
        );

        $this->entry(
            $context,
            $showcase,
            'crew-gesucht-demo-lan-vorverkauf',
            'Helfer gesucht: Schichten für die Demo-LAN',
            'Für Einlass, Bar, Technik und Turnierleitung. Nur für angemeldete Mitglieder.',
            "Wir suchen Hilfe für Einlass, Bar, Technik, Turnierleitung sowie Auf- und Abbau.\n\nSchichten übernehmt ihr in der Personalplanung, sobald ihr als Crew bestätigt seid. Wer schon einmal dabei war, bekommt wie immer die erste Auswahl.",
            audience: Audience::LoggedIn,
        );

        $withdrawn = $this->entry(
            $context,
            $showcase,
            'early-bird-verlaengert',
            'Early Bird: Verkauf bis Sonntag verlängert',
            'Doch nicht: Der Early Bird bleibt beendet.',
            "Eigentlich wollten wir den Early Bird bis Sonntag verlängern. Das haben wir wieder verworfen, der Preis gilt nicht mehr.\n\nSitzplatz und 10er Reihe sind weiter im Verkauf.",
        );

        if ($withdrawn !== null) {
            $context->as('content')->dispatch(UnpublishEntry::class, $withdrawn);
        }
    }

    /**
     * The comment thread under "Vorverkauf gestartet": questions, an answer
     * from the editorial account, a spam comment a moderator removed and a
     * self-promotion comment a helper reported.
     */
    private function launchThread(ShowcaseContext $context, ContentEntry $launch): void
    {
        $subject = $this->comments->subject('content', 'entry', (string) $launch->getKey(), (string) $launch->brand_id);
        $editor = $this->editor($context);

        $this->comments->post($context, $subject, $context->persona(Persona::Anna), 'Endlich! Ich nehme einen Sitzplatz, am liebsten wieder in Reihe B.');
        $question = $this->comments->post($context, $subject, $context->persona(Persona::Ben), 'Gilt die 10er Reihe auch, wenn wir nur sechs sind? Und können wir die restlichen Plätze später füllen?');
        $this->comments->post($context, $subject, $editor, 'Ja. Die 10er Reihe sind immer zehn Tickets, eine Mindestzahl gibt es nicht. Die übrigen Plätze weist du später zu oder lässt sie offen.', $question);
        $this->comments->post($context, $subject, $context->persona(Persona::Ben), 'Perfekt, danke! Dann legen wir los.', $question);

        $this->comments->post($context, $subject, $context->persona(Persona::David), 'Gibt es wieder ein CS2-Turnier? Wir wollen ein Team anmelden.');

        $spam = $this->comments->post($context, $subject, $this->member($context, 91), 'Günstige Tickets hier: https://example.invalid/tickets');
        $this->comments->remove($context, $spam, $editor);

        $promotion = $this->comments->post($context, $subject, $this->member($context, 104), 'Schaut mal bei meinem Stream vorbei, ich zocke jeden Abend live!');
        $this->comments->report($context, $promotion, $subject, $context->persona(Persona::Clara), ReportReason::Spam, 'Eigenwerbung ohne Bezug zum Beitrag.');
    }

    private function live1(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        $prefix = $this->livePrefix($showcase);

        $welcome = $this->entry(
            $context,
            $showcase,
            "{$prefix}-willkommen",
            'Willkommen auf der Demo-LAN Live: Programm und Hinweise',
            'Wo ihr was findet und was heute und morgen ansteht.',
            "Schön, dass ihr da seid!\n\nDas Programm hängt am Infopoint und steht auf der Seite der Veranstaltung. Die Kaffeebar ist die ganze Nacht besetzt, die Nachtruhezone liegt am Rand der Halle. Fragen zu Turnieren beantwortet die Turnierleitung, alles andere der Infopoint.\n\nViel Spaß beim Spielen!",
            commentsEnabled: true,
        );

        if ($welcome !== null) {
            $subject = $this->comments->subject('content', 'entry', (string) $welcome->getKey(), (string) $welcome->brand_id);
            $this->comments->post($context, $subject, $context->persona(Persona::Anna), 'Das WLAN am Platz ist top, danke an die Technik!');
            $this->comments->post($context, $subject, $context->persona(Persona::Hanna), 'Der Einlass lief reibungslos. Danke fürs Mitmachen!');
        }

        $this->entry(
            $context,
            $showcase,
            "{$prefix}-dringend-halbfinale",
            'Dringend: Das CS2-Halbfinale beginnt eine Stunde später',
            'Wegen eines Serverwechsels verschiebt sich das Halbfinale um eine Stunde.',
            "Wegen eines Serverwechsels beginnt das Halbfinale des CS2 5on5 Cup eine Stunde später als geplant.\n\nBitte seid trotzdem pünktlich am Turnierdesk, damit wir die Teams prüfen können. Alle anderen Turniere laufen wie im Programm.",
            type: ContentType::Announcement,
            urgency: Urgency::Urgent,
            notify: NotificationAudience::Admitted,
            mailFullText: true,
        );
    }

    /**
     * The cancellation is published while the event is still open: Close
     * (the orchestrator) cancels it right after, and an announcement to the
     * registered needs registrations that the refunds have not yet
     * cancelled.
     */
    private function cancellation(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        $this->entry(
            $context,
            $showcase,
            'turniertag-abgesagt-info',
            "Der Demo-Turniertag am {$this->date($showcase->startsAt())} fällt aus",
            'Die Halle steht nicht zur Verfügung. Bezahlte Tickets werden erstattet.',
            "Leider müssen wir den Demo-Turniertag am {$this->date($showcase->startsAt())} absagen: Die Turnhalle in Greifswald steht uns an diesem Tag nicht zur Verfügung.\n\nBezahlte Tickets erstatten wir. Ihr müsst nichts tun, das Geld geht an die Zahlungsart zurück, mit der ihr bezahlt habt. Bei Fragen meldet euch über das Hilfe-Formular.\n\nEs tut uns leid, und wir hoffen, euch bei der nächsten Demo-LAN zu sehen.",
            type: ContentType::Announcement,
            urgency: Urgency::Urgent,
            notify: NotificationAudience::Registered,
            mailFullText: true,
        );
    }

    /**
     * The report after the doors closed, with its thread.
     */
    private function afterShow(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        $report = $this->entry(
            $context,
            $showcase,
            'rueckblick-nachbericht',
            'Nachbericht: Das war die Demo-LAN Rückblick',
            'Drei Tage, volle Reihen, ein spannendes Finale. Der Rückblick der Orga.',
            "Drei Tage Demo-LAN liegen hinter uns. Die Reihen waren voll, die Turniere spannend, und die Kaffeebar hat durchgehalten.\n\nDas Finale im CS2 5on5 Cup ging bis in die letzte Runde, bei Rocket League gab es einen Überraschungssieger. Die Ergebnisse stehen auf der Turnierseite, die Fotos in der Galerie.\n\nDanke an alle Helferinnen und Helfer, an die Sponsoren und an euch. Bis zur nächsten Demo-LAN!",
            commentsEnabled: true,
        );

        if ($report === null) {
            return;
        }

        $subject = $this->comments->subject('content', 'entry', (string) $report->getKey(), (string) $report->brand_id);
        $editor = $this->editor($context);
        $base = $showcase->momentFor(ShowcasePhase::Aftermath);

        $thanks = $this->at($context, $base, 1, fn () => $this->comments->post($context, $subject, $this->member($context, 12), 'Danke an alle Helfer, das war die beste Demo-LAN bisher!'));
        $this->at($context, $base, 2, fn () => $this->comments->post($context, $subject, $context->persona(Persona::Anna), 'Ohne euch wäre es nur halb so schön. Bis zum nächsten Mal!', $thanks));
        $this->at($context, $base, 3, fn () => $this->comments->post($context, $subject, $editor, 'Danke euch! Wir packen die Fotos in die Galerie, sobald alle Bilder sortiert sind.', $thanks));

        $photos = $this->at($context, $base, 4, fn () => $this->comments->post($context, $subject, $this->member($context, 33), 'Gibt es Fotos von der Siegerehrung?'));
        $this->at($context, $base, 5, fn () => $this->comments->post($context, $subject, $editor, 'Ja, die Galerie ist online. Schau unter Galerie vorbei.', $photos));

        $spam = $this->at($context, $base, 6, fn () => $this->comments->post($context, $subject, $this->member($context, 58), 'Billige Skins, jetzt bei example.invalid kaufen!'));
        $this->at($context, $base, 7, fn () => $this->comments->remove($context, $spam, $editor));

        $rude = $this->at($context, $base, 8, fn () => $this->comments->post($context, $subject, $this->member($context, 77), 'Der Typ am Infopoint war total unfreundlich. Schlimmster Service ever.'));
        $this->at($context, $base, 9, fn () => $this->comments->report($context, $rude, $subject, $context->persona(Persona::Ben), ReportReason::Abuse, 'Persönlich beleidigend, bitte prüfen.'));
    }

    /**
     * The edition's third post is the one that stays on the site; the first
     * two are retired, which is where entries go to stop cluttering the
     * editor's list.
     */
    private function archive(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        $recap = $this->entry(
            $context,
            $showcase,
            'archiv-nachbericht',
            'Nachbericht: Zwei Jahre danach',
            'Was von der Demo-LAN Archiv geblieben ist.',
            "Die Demo-LAN Archiv ist lange vorbei. Geblieben sind die Ergebnisse, ein paar Fotos in der Galerie und die Erinnerung an eine ruhige, gut besuchte LAN.\n\nDieser Beitrag bleibt zum Nachlesen online. Die älteren Meldungen haben wir archiviert.",
            commentsEnabled: true,
        );

        if ($recap !== null) {
            $subject = $this->comments->subject('content', 'entry', (string) $recap->getKey(), (string) $recap->brand_id);
            $base = $showcase->momentFor(ShowcasePhase::Aftermath);
            $this->at($context, $base, 2, fn () => $this->comments->post($context, $subject, $this->member($context, 6), 'Damals hat alles mit zwei Tischreihen angefangen. Schön zu sehen, was daraus geworden ist.'));
            $this->at($context, $base, 3, fn () => $this->comments->post($context, $subject, $this->member($context, 18), 'Die Ergebnisse von damals habe ich noch auf dem Zettel.'));
        }

        foreach (['archiv-anmeldung-offen', 'archiv-ergebnisse-tag-eins'] as $slug) {
            $entry = ContentEntry::query()->firstWhere('slug', $slug);

            if ($entry !== null) {
                $context->as('content')->dispatch(ArchiveEntry::class, $entry);
            }
        }
    }

    /**
     * Creates an entry through `CreateEntry` and publishes it unless told
     * not to; returns it only when it created it, null when the slug exists
     * already (a repeated call adds nothing, comments included).
     */
    private function entry(
        ShowcaseContext $context,
        ShowcaseEvent $showcase,
        string $slug,
        string $title,
        string $teaser,
        string $body,
        ContentType $type = ContentType::News,
        Audience $audience = Audience::Everyone,
        bool $commentsEnabled = false,
        ?Urgency $urgency = null,
        NotificationAudience $notify = NotificationAudience::Members,
        bool $mailFullText = false,
        bool $publish = true,
        ?CarbonImmutable $publishAt = null,
    ): ?ContentEntry {
        if (ContentEntry::query()->where('slug', $slug)->exists()) {
            return null;
        }

        /** @var ContentEntry $entry */
        $entry = $context->as('content')->dispatch(
            CreateEntry::class,
            (string) $context->brand()->getKey(),
            new ContentEntryData(
                type: $type,
                title: $title,
                slug: $slug,
                audience: $audience,
                commentsEnabled: $commentsEnabled,
                teaser: $teaser,
                body: $body,
                urgency: $urgency,
                eventId: (string) $showcase->event->getKey(),
                mailFullText: $mailFullText,
                notificationAudience: $notify,
            ),
            (string) $this->editor($context)->getKey(),
        );

        if (! $publish) {
            return $entry;
        }

        /** @var ContentEntry */
        return $context->as('content')->dispatch(PublishEntry::class, $entry, $publishAt);
    }

    /**
     * The editorial voice and named moderator: the oldest member.
     */
    private function editor(ShowcaseContext $context): User
    {
        return $this->member($context, 1);
    }

    /**
     * Member `$number` (1-150), oldest first.
     */
    private function member(ShowcaseContext $context, int $number): User
    {
        return $context->members()->values()->get($number - 1) ?? $context->members()->firstOrFail();
    }

    /**
     * Runs `$callback` `$hours` after `$base` on the travelled clock; on the
     * real clock (no base) it just runs.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function at(ShowcaseContext $context, ?CarbonImmutable $base, int $hours, Closure $callback): mixed
    {
        return $context->clock()->at($base?->addHours($hours), $callback);
    }

    /**
     * "Samstag, 5. Dezember 2026" in German, in the event's own zone.
     */
    private function date(CarbonImmutable $instant): string
    {
        return $instant->setTimezone(ShowcaseStage::TIMEZONE)->settings(['locale' => 'de'])->isoFormat('dddd, D. MMMM YYYY');
    }

    private function livePrefix(ShowcaseEvent $showcase): string
    {
        return 'live-'.$showcase->startsAt()->setTimezone(ShowcaseStage::TIMEZONE)->format('Ymd');
    }
}
