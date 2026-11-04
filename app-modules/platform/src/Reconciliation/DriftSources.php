<?php

declare(strict_types=1);

namespace Konventix\Platform\Reconciliation;

use Carbon\CarbonInterface;
use RuntimeException;

/**
 * The tagged {@see DriftSource}s as one address book. A name no source answers
 * (a module that is not installed) is {@see has()}-false, which a check turns
 * into "skipped", never into false drift.
 */
final class DriftSources
{
    /**
     * @param  iterable<DriftSource>  $sources
     */
    public function __construct(private readonly iterable $sources) {}

    public function has(string $name): bool
    {
        return $this->owner($name) !== null;
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    public function scan(string $scan, ?string $after, int $limit, CarbonInterface $settledBefore, ?string $brandId): array
    {
        return $this->require($scan)->scan($scan, $after, $limit, $settledBefore, $brandId);
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, array<string, mixed>>
     */
    public function lookup(string $lookup, array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        return $this->require($lookup)->lookup($lookup, $keys);
    }

    private function require(string $name): DriftSource
    {
        return $this->owner($name) ?? throw new RuntimeException("No drift source answers [{$name}].");
    }

    private function owner(string $name): ?DriftSource
    {
        foreach ($this->sources as $source) {
            if (in_array($name, $source->provides(), true)) {
                return $source;
            }
        }

        return null;
    }
}
