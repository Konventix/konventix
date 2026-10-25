<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Slices;

use Database\Seeders\Demo\Showcase\Programme\ShowcaseAgenda;
use Database\Seeders\Demo\Showcase\Programme\ShowcaseCommunity;
use Database\Seeders\Demo\Showcase\Programme\ShowcaseFaq;
use Database\Seeders\Demo\Showcase\Programme\ShowcaseGalleries;
use Database\Seeders\Demo\Showcase\Programme\ShowcaseNews;
use Database\Seeders\Demo\Showcase\Programme\ShowcasePages;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseSlice;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\Competition;

/**
 * Slice 5 of the showcase (wave 2): **Content**, Platform's CMS (static
 * pages, the brand menu, blocks), **Agenda**, **Gallery**, **FAQ** and
 * **Community**. The work lives in the helpers under
 * `Database\Seeders\Demo\Showcase\Programme\`; this class says when each
 * runs.
 *
 * What STORY.md expects from it:
 *
 * - Brand-wide (`setUp`/`finish`): the FAQ and the community's profiles and
 *   walls first; the menu and the four pages (home with hero, countdown,
 *   ticket stats and the event hero with the capacity bar on Demo-LAN
 *   Vorverkauf; about; seating with `public-seatplan`; tournaments) once
 *   every slice has written its part, because a block names its event, plan,
 *   sponsors, gallery and competitions by ULID.
 * - Demo-LAN Vorverkauf: agenda tracks, places, published, draft and
 *   cancelled items, pause flags; the "Vorverkauf gestartet" news with its
 *   comment thread, one post scheduled for later.
 * - Demo-LAN Live: the programme with items now and next (the hub card),
 *   shoutbox lines, match chat, a muted participant, an urgent announcement
 *   to the admitted.
 * - Demo-LAN Rückblick: shoutbox history, the after-show report and a
 *   published gallery with captions, alt texts and comments.
 * - Demo-LAN Archiv: archived posts and a members-only gallery.
 * - Demo-LAN Ankündigung: the teaser post. Demo-LAN Planung: draft agenda
 *   items. Demo-Turniertag (abgesagt): the programme called off and the
 *   cancellation announcement to the registered.
 *
 * Phases. `Catalogue`: agenda and the first posts. `Live`: calling items
 * off, now/next, the competition selection, the announcements that need an
 * open event, the chat (a room closes with `EventConcluded`, so history goes
 * in before `Close`, and `PostMessage` allows five lines per ten seconds per
 * person and room). `Aftermath`: galleries and after-show posts, and a
 * second try at the competition selection. A part that depends on an earlier
 * slice (Competition's announced competitions, Floor's plan, Competition's
 * match) is skipped with a note while it is missing.
 */
final class ShowcaseProgrammeSlice implements ShowcaseSlice
{
    /**
     * The events this run seeded, keyed by event id: `finish()` tries the
     * competition selection once more for them.
     *
     * @var array<string, ShowcaseEvent>
     */
    private array $seeded = [];

    public function __construct(
        private readonly ShowcaseFaq $faq,
        private readonly ShowcaseCommunity $community,
        private readonly ShowcaseAgenda $agenda,
        private readonly ShowcaseNews $news,
        private readonly ShowcaseGalleries $galleries,
        private readonly ShowcasePages $pages,
    ) {}

    public function setUp(ShowcaseContext $context): void
    {
        $this->faq->seed($context);
        $this->community->setUp($context);
    }

    public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void
    {
        $this->seeded[(string) $event->event->getKey()] = $event;

        match ($phase) {
            ShowcasePhase::Catalogue => $this->catalogue($context, $event),
            ShowcasePhase::Live => $this->live($context, $event),
            ShowcasePhase::Aftermath => $this->aftermath($context, $event),
            default => null,
        };
    }

    public function finish(ShowcaseContext $context): void
    {
        foreach ($this->seeded as $event) {
            // An event without a published competition has nothing to select
            // (Planung, by STORY.md); one with them but no selection is a seam.
            if (! $this->agenda->selectCompetitions($context, $event) && $this->hasPublishedCompetition($event)) {
                $context->note("agenda: no competition selection for {$event->event->slug}, no announced competition in the programme's read model (Competition slice).");
            }
        }

        $this->pages->seed($context);
        $this->pages->followLiveEdition($context);
    }

    private function hasPublishedCompetition(ShowcaseEvent $event): bool
    {
        return Competition::query()
            ->where('event_id', $event->event->getKey())
            ->where('status', '!=', CompetitionStatus::Draft->value)
            ->exists();
    }

    private function catalogue(ShowcaseContext $context, ShowcaseEvent $event): void
    {
        $this->agenda->catalogue($context, $event);
        $this->news->catalogue($context, $event);
    }

    private function live(ShowcaseContext $context, ShowcaseEvent $event): void
    {
        $this->agenda->live($context, $event);
        $this->news->live($context, $event);
        $this->community->live($context, $event);
    }

    private function aftermath(ShowcaseContext $context, ShowcaseEvent $event): void
    {
        $this->news->aftermath($context, $event);
        $this->galleries->aftermath($context, $event);
        $this->agenda->selectCompetitions($context, $event);
    }
}
