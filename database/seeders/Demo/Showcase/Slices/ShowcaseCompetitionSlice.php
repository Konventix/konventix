<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Slices;

use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseSlice;

/**
 * Slice 4 of the showcase (wave 2): **Competition**, **GameOps** and
 * **Sponsoring**.
 *
 * What STORY.md expects from it:
 *
 * - Brand-wide (`setUp`): the game catalogue (CS2, Rocket League) and static
 *   servers; no reachable Spawnpoint/TMT2 connection (placeholder, disabled
 *   or absent), so the schedulers never try a real host. Four sponsors,
 *   one inactive, with light and dark logos.
 * - Demo-LAN Vorverkauf: CS2 5v5 with pre-signup open (ticket-gated, David
 *   entered), a Rocket League 2v2 collecting interest, one draft; prizes,
 *   one sponsored.
 * - Demo-LAN Live: CS2 single elimination mid-bracket (David's team
 *   captain match waiting for his result report), Rocket League group
 *   stage, a leaderboard time trial; board pauses from the agenda, a call
 *   to play, a dispute; GameOps sessions linked to real matches (one live
 *   on a static server, one waiting, one failed).
 * - Demo-LAN Rückblick: finished competitions with standings and awarded
 *   prizes; sponsors on the ended event.
 * - Demo-LAN Archiv: one finished competition.
 * - Demo-LAN Ankündigung: a competition collecting interest.
 * - Demo-Turniertag (abgesagt): its competition cancelled.
 *
 * Phases: games, disciplines and competitions in `Catalogue` (GameOps
 * before Competition: a discipline needs its game and mode), entries in
 * `Entries`, brackets in `Live`, finishing and prizes in `Live` or
 * `Aftermath`. Never call `competition:announce-*`: those backfills run
 * over every brand; project for the demo brand only. `CreatePause` refuses
 * concluded, cancelled and archived events.
 */
final class ShowcaseCompetitionSlice implements ShowcaseSlice
{
    public function setUp(ShowcaseContext $context): void {}

    public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void {}

    public function finish(ShowcaseContext $context): void {}
}
