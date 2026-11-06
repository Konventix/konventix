<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Konventix\Registration\Models\Quota;
use Spatie\LaravelData\Data;

/**
 * A quota with the registration types it covers: the list and the link's
 * answer (#738). The quota's `registrationTypes` is loaded by the caller.
 */
final class QuotaCoverageApiData extends Data
{
    /**
     * @param  list<string>  $registrationTypeIds
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly int $capacity,
        public readonly int $consumed,
        public readonly ?string $resourceTypeId,
        public readonly array $registrationTypeIds,
    ) {}

    public static function ofQuota(Quota $quota): self
    {
        return new self(
            id: (string) $quota->getKey(),
            name: $quota->name,
            capacity: $quota->capacity,
            consumed: $quota->consumed,
            resourceTypeId: $quota->resource_type_id,
            registrationTypeIds: array_values($quota->registrationTypes->pluck('id')->sort()->all()),
        );
    }
}
