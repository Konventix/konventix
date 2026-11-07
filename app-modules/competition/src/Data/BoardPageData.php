<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** The board page's one prop (board design §7.1). `board` is null until an event is chosen. */
#[TypeScript]
final class BoardPageData extends Data
{
    /**
     * @param  list<BoardEventOptionData>  $events
     */
    public function __construct(
        public readonly ?BoardData $board,
        #[DataCollectionOf(BoardEventOptionData::class)]
        public readonly array $events,
        public readonly ?string $selectedEventId,
        public readonly int $boxMinutes,
        public readonly BoardPowersData $powers,
    ) {}
}
