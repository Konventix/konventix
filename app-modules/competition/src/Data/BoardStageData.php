<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** The block modal's Tree and People tabs, loaded when the modal opens (board design §7.4). */
#[TypeScript]
final class BoardStageData extends Data
{
    /**
     * @param  list<BoardStagePersonData>  $people
     * @param  list<BoardPlayCallData>  $calls
     */
    public function __construct(
        public readonly TournamentDeskData $desk,
        #[DataCollectionOf(BoardStagePersonData::class)]
        public readonly array $people,
        #[DataCollectionOf(BoardPlayCallData::class)]
        public readonly array $calls = [],
    ) {}
}
