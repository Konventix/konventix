<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Programme;

use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Konventix\Competition\Models\Competition;
use Konventix\Event\Models\Event;
use Konventix\Gallery\Models\Gallery;
use Konventix\Platform\Actions\CreateStaticPage;
use Konventix\Platform\Actions\SaveStaticPage;
use Konventix\Platform\Actions\UpdateBrandMenu;
use Konventix\Platform\Data\Blocks\BlockData;
use Konventix\Platform\Data\BrandMenuData;
use Konventix\Platform\Data\BrandMenuItemData;
use Konventix\Platform\Data\CreateStaticPageData;
use Konventix\Platform\Data\UpdateStaticPageData;
use Konventix\Platform\Enums\BrandMenuItemKind;
use Konventix\Platform\Enums\PageVisibility;
use Konventix\Platform\Models\BrandMenuItem;
use Konventix\Platform\Models\StaticPage;
use Konventix\Resources\Models\Plan;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * The brand's own pages and menu (Platform's block CMS, STORY.md "Brand-wide"):
 *
 * - `home`: hero, the presale edition's event hero with the capacity bar
 *   switched on, its countdown, ticket sales and ticket offers, a card row,
 *   the latest news, the presale competitions, the sponsors, a gallery
 *   slider of the concluded edition, and a pointer to `about`.
 * - `about`: what the demo brand is for, in text and cards.
 * - `seating`: Resources' public seat plan of the presale edition.
 * - `tournaments`: the competition blocks Competition contributes, for the
 *   running, the presale and the concluded edition.
 *
 * The menu holds the entries the modules do not contribute to the topbar
 * themselves: Platform's navigation registry already puts the start page,
 * the events, the news and the gallery there, in the viewer's language, and
 * a second set would show every one twice. The brand's own entries follow
 * them: Turniere and Sitzplan (pages) and Hilfe (the FAQ's address; the FAQ
 * adds no entry of its own, D-FAQ-10).
 *
 * Blocks name their events, competitions, plans, sponsors and galleries by
 * ULID, so the pages are written in `finish()`, once every slice has
 * written its part. A block whose subject does not exist yet (the
 * competitions another slice seeds, the plan of a Floor slice that has not
 * run) is left out and the gap is noted; the page is written without it.
 * Existing pages and a menu that already has entries are left alone: an
 * operator may have changed them. The one exception is the live edition's
 * competition list on `tournaments`, which follows the live edition when a
 * later run rolls it over.
 *
 * The footer is the operator's and never touched here.
 */
final class ShowcasePages
{
    public const string HEADING_LIVE = 'Läuft gerade';

    public function seed(ShowcaseContext $context): void
    {
        $this->home($context);
        $this->about($context);
        $this->seating($context);
        $this->tournaments($context);
        $this->menu($context);
    }

    /**
     * Points the running-edition list on `tournaments` at the current live
     * edition when an earlier run's edition has ended and a new one took its
     * place.
     */
    public function followLiveEdition(ShowcaseContext $context): void
    {
        $page = StaticPage::query()->firstWhere('slug', 'tournaments');
        $live = $context->event(ShowcaseStage::Live);

        if ($page === null || $live === null) {
            return;
        }

        $blocks = [];
        $changed = false;

        foreach ($page->blocks ?? [] as $block) {
            $data = $block->data;

            if ($block->type === 'competition-list' && ($data['heading'] ?? null) === self::HEADING_LIVE && ($data['eventId'] ?? null) !== $live->getKey()) {
                $data['eventId'] = (string) $live->getKey();
                $changed = true;
            }

            $blocks[] = new BlockData($block->type, $data);
        }

        if ($changed) {
            $this->save($context, $page, $blocks);
        }
    }

    private function home(ShowcaseContext $context): void
    {
        if (StaticPage::query()->where('slug', 'home')->exists()) {
            return;
        }

        $presale = $context->event(ShowcaseStage::Presale);
        $blocks = [
            ['type' => 'hero', 'data' => [
                'heading' => $context->brand()->name,
                'subheading' => 'Die Demo-Marke zum Ausprobieren: Tickets kaufen, Sitzplatz wählen, Turniere spielen und mitmachen.',
                'ctaLabel' => $presale === null ? null : 'Zum Vorverkauf',
                'ctaUrl' => $presale === null ? null : '/events/'.$presale->slug,
                'imageMediaId' => ($context->media()['hero'] ?? null)?->getKey(),
            ]],
        ];

        if ($presale !== null) {
            $eventId = (string) $presale->getKey();
            $blocks[] = ['type' => 'event-hero', 'data' => ['eventId' => $eventId, 'showCapacity' => true]];
            $blocks[] = ['type' => 'countdown', 'data' => ['eventId' => $eventId, 'label' => 'Noch bis zur Demo-LAN Vorverkauf']];
            $blocks[] = ['type' => 'ticket-stats', 'data' => [
                'eventId' => $eventId,
                'mode' => 'event',
                'registrationTypeIds' => [],
                'display' => 'numbers',
                'fewLeftThreshold' => 10,
                'label' => 'Schon vergeben',
            ]];
            $blocks[] = ['type' => 'tickets-for-event', 'data' => ['eventId' => $eventId, 'heading' => 'Tickets für die Demo-LAN Vorverkauf']];
        }

        $blocks[] = ['type' => 'cards', 'data' => ['cards' => [
            ['title' => 'Tickets', 'body' => 'Sitzplatz, 10er Reihe, Besuch oder Crew: Such dir die Ticketart, die zu dir passt.', 'icon' => 'ticket'],
            ['title' => 'Turniere', 'body' => 'CS2, Rocket League und ein Zeitrennen. Melde dich allein oder mit deinem Team an.', 'icon' => 'trophy'],
            ['title' => 'Mitmachen', 'body' => 'Schichten übernehmen, im Shoutbox schreiben, Fotos anschauen und die Community kennenlernen.', 'icon' => 'users'],
        ]]];
        $blocks[] = ['type' => 'latest-news', 'data' => ['heading' => 'Neuigkeiten', 'limit' => 5]];

        if ($presale !== null && Competition::query()->where('event_id', $presale->getKey())->exists()) {
            $blocks[] = ['type' => 'competition-list', 'data' => ['eventId' => (string) $presale->getKey(), 'heading' => 'Turniere beim Vorverkauf-Event']];
        } else {
            $context->note('pages: competition list on the home page skipped, no competition at the presale edition yet (Competition slice).');
        }

        $sponsors = Sponsor::query()->orderBy('name')->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();

        if ($sponsors !== []) {
            $blocks[] = ['type' => 'sponsors', 'data' => ['sponsorIds' => $sponsors, 'heading' => 'Unsere Sponsoren', 'logoSize' => 'small']];
        } else {
            $context->note('pages: sponsors block on the home page skipped, no sponsor yet (Competition slice).');
        }

        $gallery = Gallery::query()->where('slug', 'impressionen-rueckblick')->first();

        if ($gallery !== null) {
            $blocks[] = ['type' => 'gallery-slider', 'data' => ['galleryId' => (string) $gallery->getKey(), 'autoplay' => true, 'intervalSeconds' => 6, 'showCaptions' => true, 'showGalleryLink' => true]];
        }

        $blocks[] = ['type' => 'hero', 'data' => [
            'heading' => 'Neu hier?',
            'subheading' => 'Lies, wofür die Demo-Marke da ist und wie du sie ausprobierst.',
            'ctaLabel' => 'Über die Demo-Marke',
            'ctaUrl' => '/pages/about',
            'imageMediaId' => null,
        ]];

        $this->create($context, 'home', (string) $context->brand()->name, $blocks);
    }

    private function about(ShowcaseContext $context): void
    {
        $this->create($context, 'about', 'Über die Demo-Marke', [
            ['type' => 'text', 'data' => [
                'heading' => 'Wofür ist die Demo-Marke da?',
                'body' => "Konventix Demo ist eine Übungs-Marke. Hier läuft eine Demo-LAN in allen Phasen gleichzeitig: ein abgeschlossenes Wochenende, ein laufendes, eines im Vorverkauf, eines in der Ankündigung und eines in der Planung.\n\nSo kannst du jeden Teil der Plattform an echten Daten ausprobieren, bevor du ihn bei der nächsten Veranstaltung brauchst.",
            ]],
            ['type' => 'cards', 'data' => ['cards' => [
                ['title' => 'Ausprobieren', 'body' => 'Kaufe ein Ticket mit einer Testkarte, such dir einen Platz aus und melde dich zu einem Turnier an.', 'icon' => 'ticket'],
                ['title' => 'Verstehen', 'body' => 'Öffne zu jedem Modul den passenden Bildschirm und sieh dir an, wie echte Daten darin aussehen.', 'icon' => 'sparkles'],
                ['title' => 'Üben', 'body' => 'Alles hier ist Spielmaterial. Ändere, lösche und probiere aus, nichts davon ist echt.', 'icon' => 'users'],
            ]]],
            ['type' => 'text', 'data' => [
                'heading' => 'Wo findet die Demo-LAN statt?',
                'body' => "In der Demo-Halle am Hafen in Stralsund, Hafenstraße 12. Der Turniertag findet in der Turnhalle in Greifswald statt, Schulweg 3.\n\nAlle Namen, Orte und Ereignisse auf dieser Marke sind ausgedacht.",
            ]],
        ]);
    }

    private function seating(ShowcaseContext $context): void
    {
        if (StaticPage::query()->where('slug', 'seating')->exists()) {
            return;
        }

        $presale = $context->event(ShowcaseStage::Presale);
        $plan = $presale === null ? null : Plan::query()
            ->where('event_id', $presale->getKey())
            ->whereNotNull('published_at')
            ->orderBy('name')
            ->first();

        if ($presale === null || $plan === null) {
            $context->note('pages: seating page skipped, no published plan at the presale edition yet (Floor slice).');

            return;
        }

        $this->create($context, 'seating', 'Sitzplan', [
            ['type' => 'text', 'data' => [
                'heading' => 'Sitzplan der Demo-LAN Vorverkauf',
                'body' => "Hier siehst du, welche Plätze schon vergeben sind. Mit einem Ticket wählst du deinen Platz im Plan; die 10er Reihe sitzt zusammen.\n\nBarrierefreie Plätze, die Kaffeebar, den Infopoint und die Turnierleitung findest du als Symbole im Plan.",
            ]],
            ['type' => 'public-seatplan', 'data' => [
                'eventId' => (string) $presale->getKey(),
                'planId' => (string) $plan->getKey(),
                'showLegend' => true,
                'showStations' => true,
                'showAnnotations' => true,
            ]],
        ]);
    }

    private function tournaments(ShowcaseContext $context): void
    {
        if (StaticPage::query()->where('slug', 'tournaments')->exists()) {
            return;
        }

        $live = $context->event(ShowcaseStage::Live);
        $presale = $context->event(ShowcaseStage::Presale);
        $concluded = $context->event(ShowcaseStage::Concluded);

        $blocks = [
            ['type' => 'text', 'data' => [
                'heading' => 'Turniere bei der Demo-LAN',
                'body' => "CS2 im 5-gegen-5, Rocket League im Zweierteam und ein Zeitrennen für alle, die allein antreten.\n\nDie Anmeldung läuft über das jeweilige Turnier. Für manche Turniere brauchst du vorher ein Ticket mit deinem Namen.",
            ]],
        ];

        foreach ([[$live, self::HEADING_LIVE], [$presale, 'Anmeldung offen: Demo-LAN Vorverkauf'], [$concluded, 'Ergebnisse der Demo-LAN Rückblick']] as [$event, $heading]) {
            if ($event instanceof Event && Competition::query()->where('event_id', $event->getKey())->exists()) {
                $blocks[] = ['type' => 'competition-list', 'data' => ['eventId' => (string) $event->getKey(), 'heading' => $heading]];
            }
        }

        $cup = $presale === null ? null : Competition::query()->where('event_id', $presale->getKey())->where('name', 'CS2 5on5 Cup')->first();

        if ($cup !== null) {
            $blocks[] = ['type' => 'competition-widget', 'data' => ['competitionId' => (string) $cup->getKey(), 'heading' => 'Voranmeldung zum CS2 5on5 Cup']];
            $blocks[] = ['type' => 'competition-signup-countdown', 'data' => ['competitionId' => (string) $cup->getKey(), 'label' => 'Die Voranmeldung endet in']];
        }

        $finished = $concluded === null ? null : Competition::query()->where('event_id', $concluded->getKey())->where('name', 'CS2 5on5 Cup')->first();

        if ($finished !== null) {
            $blocks[] = ['type' => 'competition-prizes', 'data' => ['competitionId' => (string) $finished->getKey(), 'heading' => 'Preise im CS2 5on5 Cup der Demo-LAN Rückblick', 'showSponsors' => true]];
        }

        if (count($blocks) === 1) {
            $context->note('pages: tournaments page holds only its text, no competition at any edition yet (Competition slice).');
        }

        $this->create($context, 'tournaments', 'Turniere', $blocks);
    }

    /**
     * Turniere and Sitzplan as page entries, Hilfe as a link; a page that
     * was not written leaves its entry out. Skipped when the brand already
     * has a menu.
     */
    private function menu(ShowcaseContext $context): void
    {
        if (BrandMenuItem::query()->exists()) {
            return;
        }

        $items = [];

        foreach (['tournaments' => 'tournaments', 'seating' => 'seating'] as $key => $slug) {
            $page = StaticPage::query()->firstWhere('slug', $slug);

            if ($page !== null) {
                $items[] = new BrandMenuItemData(key: $key, kind: BrandMenuItemKind::Page, pageId: (string) $page->getKey());
            }
        }

        $items[] = new BrandMenuItemData(key: 'help', kind: BrandMenuItemKind::Url, label: 'Hilfe', url: '/help');

        $context->as('platform')->dispatch(UpdateBrandMenu::class, $context->operator(), new BrandMenuData((string) $context->brand()->getKey(), $items));
    }

    /**
     * Creates the page and publishes it with its blocks; an existing page
     * is left as it is.
     *
     * @param  list<array{type: string, data: array<string, mixed>}>  $blocks
     */
    private function create(ShowcaseContext $context, string $slug, string $title, array $blocks): void
    {
        if (StaticPage::query()->where('slug', $slug)->exists()) {
            return;
        }

        /** @var StaticPage $page */
        $page = $context->as('platform')->dispatch(CreateStaticPage::class, $context->brand(), new CreateStaticPageData($title, $slug));

        $this->save($context, $page, array_map(
            fn (array $block): BlockData => new BlockData($block['type'], $block['data']),
            $blocks,
        ));
    }

    /**
     * @param  list<BlockData>  $blocks
     */
    private function save(ShowcaseContext $context, StaticPage $page, array $blocks): void
    {
        $context->as('platform')->dispatch(SaveStaticPage::class, $page, new UpdateStaticPageData(
            title: $page->title,
            slug: $page->slug,
            published: true,
            blocks: $blocks,
            visibility: PageVisibility::Public,
        ));
    }
}
