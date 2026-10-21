<?php

declare(strict_types=1);

namespace Konventix\Competition\Blocks;

use Konventix\Competition\Data\Blocks\CompetitionPrizesBlockData;
use Konventix\Competition\Data\Blocks\CompetitionPrizesBlockResolvedData;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\EventSummary;
use Konventix\Competition\Prizes\PrizeShowcase;
use Konventix\Platform\Blocks\BlockType;
use Konventix\Platform\Blocks\HasBlockEditor;
use Konventix\Platform\Blocks\ResolvesBlockProps;
use Konventix\Platform\Blocks\ViewerIndependent;

/**
 * The "Competition prizes" page block (competition sponsors and prizes
 * design §5, D-CSP-09): the stored payload is one competition ULID, a
 * heading and a switch; `resolve()` turns it into the competition page's
 * prize cards and sponsor row inside Competition (ADR-0003's block
 * contract), through `PrizeShowcase`, so the block and the page cannot
 * disagree. A draft competition, one whose event is not public, or an id
 * this brand does not have resolves to nothing; odd stored shapes are
 * normalised rather than thrown on, so a hand-edited row cannot take a
 * public page down.
 *
 * Viewer-independent (D-PLT-15): a draft resolves to nothing for everyone,
 * editors included.
 */
final class CompetitionPrizesBlock implements BlockType, HasBlockEditor, ResolvesBlockProps, ViewerIndependent
{
    public const string KEY = 'competition-prizes';

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'competition';
    }

    public function component(): string
    {
        return 'competition/blocks/CompetitionPrizesBlock';
    }

    public function dataClass(): string
    {
        return CompetitionPrizesBlockData::class;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function resolve(array $data): array
    {
        $competitionId = is_string($data['competitionId'] ?? null) ? $data['competitionId'] : '';
        $heading = is_string($data['heading'] ?? null) ? trim($data['heading']) : '';
        $showSponsors = ($data['showSponsors'] ?? true) === true;
        $empty = (new CompetitionPrizesBlockResolvedData(heading: null, competitionName: null, competitionUrl: null, prizes: [], sponsors: []))->toArray();

        if ($competitionId === '') {
            return $empty;
        }

        /** @var Competition|null $competition */
        $competition = Competition::query()->whereKey($competitionId)->first();

        if ($competition === null || ! $competition->status->isPubliclyVisible()) {
            return $empty;
        }

        /** @var EventSummary|null $event */
        $event = EventSummary::query()->where('event_id', $competition->event_id)->first();

        if ($event === null || $event->name === null || ! $event->isPublic()) {
            return $empty;
        }

        $showcase = app(PrizeShowcase::class);
        $now = now();

        return (new CompetitionPrizesBlockResolvedData(
            heading: $heading === '' ? null : $heading,
            competitionName: $competition->name,
            competitionUrl: route('competition.page', ['slug' => $event->slug, 'competition' => $competition->slug], absolute: false),
            prizes: $showcase->prizesFor([$competition], $now)[$competition->id] ?? [],
            sponsors: $showSponsors ? ($showcase->sponsorsFor([$competition], $now)[$competition->id] ?? []) : [],
        ))->toArray();
    }

    public function label(): string
    {
        return __('Competition prizes');
    }

    public function editorComponent(): string
    {
        return 'competition/blocks/editors/CompetitionPrizesEditor';
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultData(): array
    {
        return ['competitionId' => '', 'heading' => null, 'showSponsors' => true];
    }
}
