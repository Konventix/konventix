<?php

declare(strict_types=1);

namespace Konventix\Registration\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Konventix\Registration\Models\EventSummary;

/**
 * How the token API names an event (ADR-0073): its ULID, or `slug:<slug>`.
 * Registration may not read Event's models (ADR-0004), so the event is
 * resolved through its own read model; `BrandScope` keeps another brand's
 * event out (`ResolveApiBrand` set the token's brand). A key of neither
 * shape matches nothing — the caller's `firstOrFail()` answers 404.
 */
trait FindsEventByApiKey
{
    /**
     * @return Builder<EventSummary>
     */
    private function eventByKey(string $key): Builder
    {
        $query = EventSummary::query();

        return match (true) {
            Str::isUlid($key) => $query->where('event_id', $key),
            str_starts_with($key, 'slug:') && strlen($key) > 5 => $query->where('slug', substr($key, 5)),
            default => $query->whereRaw('1 = 0'),
        };
    }
}
