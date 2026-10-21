<?php

declare(strict_types=1);

namespace Konventix\Competition\Data\Blocks;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the four Competition blocks hand their editors through the
 * editor-context hook (`Platform\Blocks\ProvidesEditorContext`, D-PLT-15):
 * the page brand's events that have competitions, and its competitions. Every
 * one of the four types contributes the same Data under its own key, and the
 * composer gives each editor only its own entry — nothing is fetched by the
 * editor afterwards.
 */
#[TypeScript]
final class CompetitionBlockOptionsData extends Data
{
    /**
     * @param  list<CompetitionBlockEventOptionData>  $events
     * @param  list<CompetitionBlockCompetitionOptionData>  $competitions
     */
    public function __construct(
        #[DataCollectionOf(CompetitionBlockEventOptionData::class)]
        public readonly array $events,
        #[DataCollectionOf(CompetitionBlockCompetitionOptionData::class)]
        public readonly array $competitions,
    ) {}
}
