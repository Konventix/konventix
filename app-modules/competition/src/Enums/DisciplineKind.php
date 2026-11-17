<?php

declare(strict_types=1);

namespace Konventix\Competition\Enums;

/**
 * What kind of thing is being contested (ADR-0024).
 *
 * The ADR's central move: "a video game is one kind of discipline; a pinball
 * table, a quiz format and a judged contest are others. GameOps handles only
 * the disciplines that are video games." Duration hints, eligibility and
 * scoring hang off `Discipline` uniformly, so there is no null-game case to
 * fall back from and no null-safe chain in every consumer.
 *
 * The kind is a label for filters and copy (D-GOP-30, amends ADR-0024 and
 * ADR-0062): whether a match is run on a server is the game mode's
 * published capability (`GameCatalogueEntry::capabilities()`), never the
 * kind. A discipline without a game is entirely self-contained, which is why
 * Competition stays useful with GameOps switched off.
 */
enum DisciplineKind: string
{
    case VideoGame = 'video_game';
    case Tabletop = 'tabletop';
    case Quiz = 'quiz';
    case Judged = 'judged';
}
