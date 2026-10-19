<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The whole mapping, saved at once (#534). A typed array rather than a
 * `DataCollection` (the `TicketManagerData` note on the transformer).
 */
#[TypeScript]
final class ConsoleOidcRoleMappingsData extends Data
{
    /**
     * @param  array<int, ConsoleOidcRoleMappingData>  $mappings
     */
    public function __construct(
        /** @var array<int, ConsoleOidcRoleMappingData> */
        #[DataCollectionOf(ConsoleOidcRoleMappingData::class)]
        public readonly array $mappings = [],
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'mappings' => ['present', 'array', 'max:200'],
            'mappings.*.group' => ['required', 'string', 'max:255'],
            'mappings.*.roleId' => ['required', 'string', 'max:26'],
        ];
    }
}
