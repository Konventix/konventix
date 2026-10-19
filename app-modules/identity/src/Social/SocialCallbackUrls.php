<?php

declare(strict_types=1);

namespace Konventix\Identity\Social;

use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\OperatorContext;

/**
 * The redirect URLs a provider's application must know (#533, R11): the
 * callback on every brand host — primary hosts first, then alphabetical —
 * and on the console host, because the callback is built per request on the
 * host the person came from and a provider only redirects to a registered
 * URL. Empty for a provider with nothing to register (Steam).
 */
final class SocialCallbackUrls
{
    /**
     * @return list<string>
     */
    public function for(SocialProvider $provider): array
    {
        if ($provider->callbackUrlLimit() === null) {
            return [];
        }

        $path = route('social.callback', ['provider' => $provider->key()], absolute: false);

        // Through the Brand relation: Platform's BrandDomain model is not
        // Identity's to import (ADR-0004).
        /** @var list<string> $hosts */
        $hosts = Brand::query()->with('domains')->get()
            ->flatMap(static fn (Brand $brand) => $brand->domains)
            ->sortBy([['is_primary', 'desc'], ['host', 'asc']])
            ->pluck('host')
            ->all();

        $operator = app(OperatorContext::class)->current()
            ?? Operator::query()->orderBy('created_at')->first();
        $consoleHost = $operator?->admin_host;

        if (is_string($consoleHost) && $consoleHost !== '') {
            $hosts[] = $consoleHost;
        }

        return array_values(array_unique(array_map(
            static fn (string $host): string => 'https://'.$host.$path,
            $hosts,
        )));
    }
}
