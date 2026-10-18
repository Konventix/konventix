<?php

declare(strict_types=1);

namespace Konventix\Registration\Lookups;

use Illuminate\Database\Eloquent\Collection;
use Konventix\Registration\Models\Registrant;

/**
 * Display name and e-mail of registrants, from this module's own read model
 * (ADR-0004), for console pages and the export. Not a Query: the ids come
 * from rows the page's Query has already narrowed, and the read model is
 * operator-global by design (accounts are not brand-owned, ADR-0016).
 */
final class RegistrantDirectory
{
    /**
     * @param  list<string>  $userIds
     * @return Collection<string, Registrant>
     */
    public function byIds(array $userIds): Collection
    {
        /** @var Collection<string, Registrant> */
        return Registrant::query()
            ->whereIn('id', $userIds)
            ->get()
            ->keyBy('id');
    }
}
