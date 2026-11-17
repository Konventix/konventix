<?php

declare(strict_types=1);

namespace Konventix\Platform\Operators;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Models\Brand;

/**
 * Where the brand site's profile menu sends a signed-in person into the
 * console (#791): the console's origin for the current brand, or null when
 * they may not enter it. Who may is `ConsoleScope`'s call — a role in this
 * brand with `platform.access-admin`, or the same capability on an
 * operator-scope role — asked of a private instance, so the request's own
 * scope and the permission team id stay untouched on a brand host.
 *
 * The origin is `OperatorSettings::adminBaseUrlForBrand()`'s, the one every
 * mail that links into the console uses. Bound scoped: memoised for the rest
 * of the request, and behind that cached per brand and person for a minute
 * (`BrandCache`), so the three role queries are not paid on every page. A
 * role granted or revoked shows in the menu within that minute; the console
 * itself enforces entry on every request, so a stale link only ever leads to
 * its 403 page.
 */
final class ConsoleEntryLink
{
    private const TTL_SECONDS = 60;

    /** @var array<string, string|null> */
    private array $memo = [];

    public function __construct(
        private readonly OperatorSettings $settings,
    ) {}

    public function for(?Authenticatable $user, ?Brand $brand): ?string
    {
        if ($user === null || $brand === null) {
            return null;
        }

        $key = $brand->getKey().':'.$user->getAuthIdentifier();

        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }

        /** @var array{url: string|null} $cached */
        $cached = app(BrandCache::class)->remember(
            (string) $brand->getKey(),
            'console-entry:'.$user->getAuthIdentifier(),
            fn (): array => ['url' => $this->resolve($user, $brand)],
            self::TTL_SECONDS,
        );

        return $this->memo[$key] = $cached['url'];
    }

    private function resolve(Authenticatable $user, Brand $brand): ?string
    {
        $operator = $brand->operator;

        if ($operator === null) {
            return null;
        }

        $scope = new ConsoleScope;
        $scope->resolve($operator, $user);

        if (! $scope->mayEnter((string) $brand->getKey())) {
            return null;
        }

        return $this->settings->adminBaseUrlForBrand((string) $brand->getKey());
    }
}
