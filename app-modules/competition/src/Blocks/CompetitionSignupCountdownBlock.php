<?php

declare(strict_types=1);

namespace Konventix\Competition\Blocks;

use Konventix\Competition\Blocks\Concerns\ReadsStoredBlockPayload;
use Konventix\Competition\Data\Blocks\CompetitionCountdownBlockData;
use Konventix\Competition\Data\Blocks\CompetitionCountdownBlockResolvedData;
use Konventix\Platform\Blocks\BlockEditorTarget;
use Konventix\Platform\Blocks\BlockType;
use Konventix\Platform\Blocks\HasBlockEditor;
use Konventix\Platform\Blocks\LimitsCacheTtl;
use Konventix\Platform\Blocks\ProvidesEditorContext;
use Konventix\Platform\Blocks\ResolvesBlockProps;
use Konventix\Platform\Blocks\ViewerIndependent;
use Spatie\LaravelData\Data;

/**
 * The "Signup countdown" page block (D-CMP-46): counts down to a
 * competition's `signup_closes_at` and says "closed" once it has passed.
 * Event's countdown block has no after-state — it shows four zeros forever;
 * this one has two: the server resolves `state` (a signup that is closed,
 * running, finished or called off renders as a sentence, never as a timer),
 * and the shared `CountdownTimer` swaps to the same sentence in the browser
 * the moment a page that was open when the clock ran out reaches zero.
 *
 * The target is the competition's own instant, computed here and never in the
 * frontend. A competition without a close has nothing to count down to; the
 * component says the signup is open instead. Viewer-independent, and
 * `cacheTtlFor()` keeps the shared rendering from outliving the competition's
 * next signup opening or closing.
 */
final class CompetitionSignupCountdownBlock implements BlockType, HasBlockEditor, LimitsCacheTtl, ProvidesEditorContext, ResolvesBlockProps, ViewerIndependent
{
    use ReadsStoredBlockPayload;

    public const string KEY = 'competition-signup-countdown';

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
        return 'competition/blocks/CompetitionCountdownBlock';
    }

    public function dataClass(): string
    {
        return CompetitionCountdownBlockData::class;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function resolve(array $data): array
    {
        $reader = app(CompetitionBlockReader::class);
        $found = $reader->listedCompetition($this->stringOf($data, 'competitionId'));

        if ($found === null) {
            return CompetitionCountdownBlockResolvedData::notFound()->toArray();
        }

        [$competition, $event] = $found;

        return new CompetitionCountdownBlockResolvedData(
            found: true,
            label: $this->optionalTextOf($data, 'label'),
            eventName: $event->name,
            timezone: $event->timezone,
            competition: $reader->card($competition, $event),
        )->toArray();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function cacheTtlFor(array $data, int $maxSeconds): int
    {
        return app(CompetitionBlockReader::class)->ttlForCompetition($this->stringOf($data, 'competitionId'), $maxSeconds);
    }

    public function editorContext(BlockEditorTarget $target): ?Data
    {
        return app(CompetitionBlockOptions::class)->for($target);
    }

    public function label(): string
    {
        return __('Signup countdown');
    }

    public function editorComponent(): string
    {
        return 'competition/blocks/editors/CompetitionCountdownEditor';
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultData(): array
    {
        return ['competitionId' => '', 'label' => null];
    }
}
