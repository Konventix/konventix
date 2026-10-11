<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * `admin/competitions/{competition}/chat` (spec A7.2): every room of one
 * competition the desk works from, in the inbox's order, and whether this
 * console user may confirm a game-server result here.
 */
#[TypeScript]
final class DeskInboxData extends Data
{
    /**
     * @param  array<int, DeskInboxRoomData>  $rooms
     */
    public function __construct(
        public readonly string $competitionId,
        public readonly string $name,
        #[DataCollectionOf(DeskInboxRoomData::class)]
        public readonly array $rooms,
        public readonly bool $canRecord,
        /** The console user holds a desk power: a moderator without one reaches the inbox only, the desk would refuse them. */
        public readonly bool $canOpenDesk = true,
    ) {}
}
