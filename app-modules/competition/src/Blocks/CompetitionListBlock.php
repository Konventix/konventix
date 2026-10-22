<?php

declare(strict_types=1);

namespace Konventix\Competition\Blocks;

use Konventix\Competition\Blocks\Concerns\ReadsStoredBlockPayload;
use Konventix\Competition\Data\Blocks\CompetitionListBlockData;
use Konventix\Competition\Data\Blocks\CompetitionListBlockResolvedData;
use Konventix\Platform\Blocks\BlockEditorTarget;
use Konventix\Platform\Blocks\BlockType;
use Konventix\Platform\Blocks\HasBlockEditor;
use Konventix\Platform\Blocks\LimitsCacheTtl;
use Konventix\Platform\Blocks\ProvidesEditorContext;
use Konventix\Platform\Blocks\ResolvesBlockProps;
use Konventix\Platform\Blocks\ViewerIndependent;
use Spatie\LaravelData\Data;

/**
 * The "Competitions of an event" page block (D-CMP-46): every competition of
 * one event that is not a draft, each with the state of its signup — open,
 * full, closed, not open yet, running, finished, called off — its signup
 * close, its utilisation, and a button to its page. A page that advertises the
 * tournaments before the event starts is the point of the whole pre-signup
 * wave (D-CMP-37); there is no waiting list to offer (D-CMP-38).
 *
 * The stored payload is one event ULID and a heading; everything else is read
 * at render time by {@see CompetitionBlockReader}, which owes the listing
 * rule (a publicly listed event, never a draft competition) and answers
 * `found: false` otherwise.
 *
 * Viewer-independent (D-PLT-15): nothing in the props reads the viewer — the
 * button is a plain link to the competition's page, where signing in and
 * entering happen. `cacheTtlFor()` keeps the shared rendering from outliving
 * the next signup opening or closing among the event's competitions, so a
 * "Sign up" button turns into "Closed" on time.
 */
final class CompetitionListBlock implements BlockType, HasBlockEditor, LimitsCacheTtl, ProvidesEditorContext, ResolvesBlockProps, ViewerIndependent
{
    use ReadsStoredBlockPayload;

    public const string KEY = 'competition-list';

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
        return 'competition/blocks/CompetitionListBlock';
    }

    public function dataClass(): string
    {
        return CompetitionListBlockData::class;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function resolve(array $data): array
    {
        $reader = app(CompetitionBlockReader::class);
        $event = $reader->listedEvent($this->stringOf($data, 'eventId'));

        if ($event === null) {
            return CompetitionListBlockResolvedData::notFound()->toArray();
        }

        return new CompetitionListBlockResolvedData(
            found: true,
            heading: $this->optionalTextOf($data, 'heading') ?? $event->name,
            eventName: $event->name,
            eventUrl: $reader->overviewUrlOf($event),
            timezone: $event->timezone,
            competitions: $reader->cards($reader->competitionsOf($event), $event),
        )->toArray();
    }

    /**
     * Not past the next signup opening or closing among the event's
     * competitions.
     *
     * @param  array<string, mixed>  $data
     */
    public function cacheTtlFor(array $data, int $maxSeconds): int
    {
        return app(CompetitionBlockReader::class)->ttlForEvent($this->stringOf($data, 'eventId'), $maxSeconds);
    }

    public function editorContext(BlockEditorTarget $target): ?Data
    {
        return app(CompetitionBlockOptions::class)->for($target);
    }

    public function label(): string
    {
        return __('Competitions of an event');
    }

    public function editorComponent(): string
    {
        return 'competition/blocks/editors/CompetitionListEditor';
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultData(): array
    {
        return ['eventId' => '', 'heading' => null];
    }
}
