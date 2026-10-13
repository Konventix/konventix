<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Illuminate\Database\Eloquent\Collection;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Platform\Caching\BrandCache;

/**
 * A brand's live settlement accounts for display, from `BrandCache` scope
 * `settlement` (0.24.2 A5). Bound `scoped()`: the one piece of state, this
 * request's rehydrated collection, never outlives the request on an Octane
 * worker, and a write in this request {@see forget()}s it.
 * Credential-less by construction ({@see SettlementAccount::DISPLAY_COLUMNS}).
 */
final class SettlementAccountSnapshots
{
    /** @var array<string, Collection<int, SettlementAccount>> */
    private array $live = [];

    /**
     * @return Collection<int, SettlementAccount>
     */
    public function liveFor(string $brandId): Collection
    {
        return $this->live[$brandId] ??= $this->hydrate($brandId);
    }

    public function forget(string $brandId): void
    {
        unset($this->live[$brandId]);
    }

    /**
     * @return Collection<int, SettlementAccount>
     */
    private function hydrate(string $brandId): Collection
    {
        /** @var array{rows: list<array<string, mixed>>} $entry */
        $entry = app(BrandCache::class)->rememberIn(
            $brandId,
            'settlement',
            'live-accounts',
            static fn (): array => ['rows' => SettlementAccount::displayRowsFor($brandId)],
        );

        return new Collection(array_map(SettlementAccount::fromDisplayRow(...), $entry['rows']));
    }
}
