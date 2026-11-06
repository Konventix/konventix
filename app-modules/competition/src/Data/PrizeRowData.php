<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Models\CompetitionPrize;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One prize as the console form edits it (competition sponsors and prizes
 * design §4): the stored values, ULIDs as they are.
 */
#[TypeScript]
final class PrizeRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $placement,
        public readonly string $prize,
        public readonly ?string $description,
        public readonly ?string $imageMediaId,
        public readonly ?string $sponsorId,
    ) {}

    public static function ofPrize(CompetitionPrize $prize): self
    {
        return new self(
            id: (string) $prize->getKey(),
            placement: $prize->placement,
            prize: $prize->prize,
            description: $prize->description,
            imageMediaId: $prize->image_media_id,
            sponsorId: $prize->sponsor_id,
        );
    }

    /**
     * @param  iterable<CompetitionPrize>  $prizes
     * @return list<self>
     */
    public static function ofPrizes(iterable $prizes): array
    {
        $rows = [];

        foreach ($prizes as $prize) {
            $rows[] = self::ofPrize($prize);
        }

        return $rows;
    }
}
