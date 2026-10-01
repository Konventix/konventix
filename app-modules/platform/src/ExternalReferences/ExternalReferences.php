<?php

declare(strict_types=1);

namespace Konventix\Platform\ExternalReferences;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Models\ExternalReference;

/**
 * Idempotency for imports (spec §4.2): the same (source, type, reference,
 * brand) always answers the same entity. Must run inside the caller's
 * transaction, so the reference and the entity commit or roll back together.
 */
final class ExternalReferences
{
    public function find(string $source, string $entityType, string $reference, ?string $brandId): ?string
    {
        $id = $this->query($source, $entityType, $reference, $brandId)->value('entity_id');

        return $id === null ? null : (string) $id;
    }

    /**
     * @param  callable(): string  $create
     */
    public function claim(string $source, string $entityType, string $reference, ?string $brandId, callable $create): ClaimResult
    {
        return DB::transaction(function () use ($source, $entityType, $reference, $brandId, $create): ClaimResult {
            $this->serialise($source, $entityType, $reference, $brandId);
            $existing = $this->query($source, $entityType, $reference, $brandId)->lockForUpdate()->value('entity_id');

            if ($existing !== null) {
                return new ClaimResult((string) $existing, false);
            }

            $id = $create();
            $this->insert($source, $entityType, $reference, $brandId, $id);

            return new ClaimResult($id, true);
        });
    }

    public function record(string $source, string $entityType, string $reference, ?string $brandId, string $entityId): ClaimResult
    {
        return DB::transaction(function () use ($source, $entityType, $reference, $brandId, $entityId): ClaimResult {
            $this->serialise($source, $entityType, $reference, $brandId);
            $existing = $this->query($source, $entityType, $reference, $brandId)->lockForUpdate()->value('entity_id');

            if ($existing === null) {
                $this->insert($source, $entityType, $reference, $brandId, $entityId);

                return new ClaimResult($entityId, true);
            }

            if ((string) $existing !== $entityId) {
                throw new ExternalReferenceConflict("{$source}/{$entityType}/{$reference} already points at another entity.");
            }

            return new ClaimResult($entityId, false);
        });
    }

    /**
     * A row lock on a row that does not exist yet locks nothing; the advisory
     * lock serialises concurrent callers per reference until commit, so the
     * second one reads the committed row instead of hitting the unique index.
     */
    private function serialise(string $source, string $entityType, string $reference, ?string $brandId): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [implode('|', [$source, $brandId ?? '', $entityType, $reference])]);
    }

    private function insert(string $source, string $entityType, string $reference, ?string $brandId, string $entityId): void
    {
        ExternalReference::query()->create([
            'brand_id' => $brandId,
            'source' => $source,
            'entity_type' => $entityType,
            'reference' => $reference,
            'entity_id' => $entityId,
        ]);
    }

    /**
     * @return Builder<ExternalReference>
     */
    private function query(string $source, string $entityType, string $reference, ?string $brandId): Builder
    {
        return ExternalReference::query()
            ->where('source', $source)
            ->where('entity_type', $entityType)
            ->where('reference', $reference)
            ->when($brandId === null, fn ($q) => $q->whereNull('brand_id'), fn ($q) => $q->where('brand_id', $brandId));
    }
}
