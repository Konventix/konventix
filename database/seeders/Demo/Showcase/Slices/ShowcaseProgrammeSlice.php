<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Slices;

use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseSlice;

/**
 * Slice 5 of the showcase (wave 2): **Content**, Platform's CMS (static
 * pages, the brand menu, blocks), **Agenda**, **Gallery**, **FAQ** and
 * **Community**.
 *
 * What STORY.md expects from it:
 *
 * - Brand-wide (`setUp`/`finish`): the menu Start, Veranstaltungen, News,
 *   Turniere, Sitzplan, Galerie, Hilfe; static pages home (hero, countdown
 *   and ticket-stats on Demo-LAN Vorverkauf, event-hero with the capacity
 *   bar on), about, seating (`public-seatplan`), tournaments; FAQ
 *   categories and entries, one draft, one members-only.
 * - Demo-LAN Vorverkauf: agenda tracks and locations, published and draft
 *   items; the "Vorverkauf gestartet" news, one scheduled for later.
 * - Demo-LAN Live: shoutbox lines, match chat, a muted participant, public
 *   profiles with wall posts; agenda items now and next (hub card); an
 *   urgent announcement.
 * - Demo-LAN Rückblick: a published gallery with captions, alt texts and
 *   comments; an after-show news post.
 * - Demo-LAN Archiv: a members-only gallery, archived news.
 * - Demo-LAN Ankündigung: the landing teaser, a teaser news post.
 * - Demo-LAN Planung: draft agenda items.
 * - Demo-Turniertag (abgesagt): the cancellation announcement to the
 *   registered people (`Aftermath`).
 *
 * Phases: agenda in `Catalogue`, chat and walls in `Live` (EventConcluded
 * closes the rooms, so history goes in before `Close`; `PostMessage` allows
 * five lines per ten seconds per person and room), galleries and after-show
 * news in `Aftermath`. A page pointing at an event reads it with
 * `$context->event(ShowcaseStage::Presale)` in `finish()`.
 */
final class ShowcaseProgrammeSlice implements ShowcaseSlice
{
    public function setUp(ShowcaseContext $context): void {}

    public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void {}

    public function finish(ShowcaseContext $context): void {}
}
