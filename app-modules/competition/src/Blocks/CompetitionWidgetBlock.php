<?php

declare(strict_types=1);

namespace Konventix\Competition\Blocks;

use Konventix\Competition\Blocks\Concerns\ReadsStoredBlockPayload;
use Konventix\Competition\Data\Blocks\CompetitionWidgetBlockData;
use Konventix\Competition\Data\Blocks\CompetitionWidgetBlockResolvedData;
use Konventix\Platform\Blocks\BlockEditorTarget;
use Konventix\Platform\Blocks\BlockType;
use Konventix\Platform\Blocks\HasBlockEditor;
use Konventix\Platform\Blocks\LimitsCacheTtl;
use Konventix\Platform\Blocks\ProvidesEditorContext;
use Konventix\Platform\Blocks\ResolvesBlockProps;
use Konventix\Platform\Blocks\ViewerIndependent;
use Spatie\LaravelData\Data;

/**
 * The "Competition" page block (D-CMP-46): one competition as a widget — its
 * key facts (discipline, format, team size, start), its utilisation
 * (`entries / max_entrants`), the state of its signup with the close, and the
 * button to its page. The single-competition counterpart of
 * {@see CompetitionListBlock}, with the same listing rule and the same
 * viewer-independence: the button is a link, so a visitor who is signed in,
 * ticketed or neither sees the same widget (signing up happens on the page).
 *
 * `cacheTtlFor()` keeps the shared rendering from outliving the competition's
 * next signup opening or closing.
 */
final class CompetitionWidgetBlock implements BlockType, HasBlockEditor, LimitsCacheTtl, ProvidesEditorContext, ResolvesBlockProps, ViewerIndependent
{
    use ReadsStoredBlockPayload;

    public const string KEY = 'competition-widget';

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
        return 'competition/blocks/CompetitionWidgetBlock';
    }

    public function dataClass(): string
    {
        return CompetitionWidgetBlockData::class;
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
            return CompetitionWidgetBlockResolvedData::notFound()->toArray();
        }

        [$competition, $event] = $found;

        return new CompetitionWidgetBlockResolvedData(
            found: true,
            heading: $this->optionalTextOf($data, 'heading') ?? $competition->name,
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
        return __('Single competition');
    }

    public function editorComponent(): string
    {
        return 'competition/blocks/editors/CompetitionWidgetEditor';
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultData(): array
    {
        return ['competitionId' => '', 'heading' => null];
    }
}
