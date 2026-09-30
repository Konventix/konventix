<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The Event › Sponsors save: the chosen ids in display order. `distinct`
 * answers a hand-built duplicate with a form error before it can reach the
 * unique index (Review Focus 2); that each id is a sponsor of the event's
 * brand is `SyncEventSponsors`' check.
 */
#[TypeScript]
final class EventSponsorSelectionInput extends Data
{
    /**
     * @param  list<string>  $sponsorIds
     */
    public function __construct(
        #[LiteralTypeScriptType('string[]')]
        public readonly array $sponsorIds = [],
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'sponsorIds' => ['present', 'array', 'list', 'max:50'],
            'sponsorIds.*' => ['required', 'string', 'ulid', 'distinct'],
        ];
    }
}
