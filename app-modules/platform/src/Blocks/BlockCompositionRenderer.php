<?php

declare(strict_types=1);

namespace Konventix\Platform\Blocks;

use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Caching\GuestPageCache;

/**
 * Turns a stored `{type, data}` block list into the `{key, component,
 * props}` shape the Vue side consumes. Extracted from StaticPageRenderer so
 * the footer's columns (slice 21b) render through exactly the same registry
 * gate and the same server-side resolution hook as a page.
 *
 * Blocks whose type is unknown or whose module is inactive for the brand are
 * skipped, not errors: a composition survives a module being switched off.
 */
class BlockCompositionRenderer
{
    public function __construct(
        private readonly BlockRegistry $registry,
        private readonly BrandCache $cache,
    ) {}

    /**
     * @param  iterable<int, array{type?: string, data?: array<string, mixed>}>  $blocks
     * @return list<array{key: string, component: string, props: array<string, mixed>}>
     */
    public function render(iterable $blocks): array
    {
        $rendered = [];

        foreach ($blocks as $block) {
            $type = $this->registry->resolveActive((string) ($block['type'] ?? ''));

            if ($type !== null) {
                $rendered[] = $this->renderOne($type, $block['data'] ?? []);
            }
        }

        return $rendered;
    }

    /**
     * Same output as `render()`. Block types that declare themselves
     * {@see ViewerIndependent} are rendered once per window and brand
     * version, per blocks/locale/URL root (resolved blocks may build absolute
     * URLs), and shared by every viewer; any other type is stored as a
     * placeholder and resolved live for each request — a type nobody
     * classified costs speed, never a leak between viewers. A type that
     * limits its own freshness ({@see LimitsCacheTtl}) shortens the window.
     *
     * Where a block on the composition limits its freshness, the guest page
     * cache is told how long the rendering stays true
     * ({@see GuestPageCache::limitTtl()}): the remaining window of the shared
     * part, and each live block's own limit at this moment. A page holding
     * such a block is then not kept fresh past the moment the block flips
     * (a sale opening), however long its route would otherwise keep it.
     *
     * @param  iterable<int, array{type?: string, data?: array<string, mixed>}>  $blocks
     * @return list<array{key: string, component: string, props: array<string, mixed>}>
     */
    public function renderCached(int|string $brandId, iterable $blocks, int $ttl = 60): array
    {
        $blocks = is_array($blocks) ? $blocks : iterator_to_array($blocks, false);
        $key = 'blocks:'.sha1((string) json_encode($blocks)).':'.app()->getLocale().'@'.url('/');

        /** @var array{ttl: int, limitedUntil: int|null, template: list<array{live: false, rendered: array{key: string, component: string, props: array<string, mixed>}}|array{live: true, type: string, data: array<string, mixed>}>} $entry */
        $entry = $this->cache->remember($brandId, $key, function () use ($blocks, $ttl): array {
            $template = [];
            $window = $ttl;
            $limited = false;

            foreach ($blocks as $block) {
                $type = $this->registry->resolveActive((string) ($block['type'] ?? ''));

                if ($type === null) {
                    continue;
                }

                /** @var array<string, mixed> $data */
                $data = $block['data'] ?? [];

                if (! $type instanceof ViewerIndependent) {
                    $template[] = ['live' => true, 'type' => $type->key(), 'data' => $data];

                    continue;
                }

                if ($type instanceof LimitsCacheTtl) {
                    $window = min($window, $type->cacheTtlFor($data, $ttl));
                    $limited = true;
                }

                $template[] = ['live' => false, 'rendered' => $this->renderOne($type, $data)];
            }

            // Through JSON: resolved props may hold Data objects or dates, and only
            // plain arrays survive the cache's unserialize allowlist.
            $plain = json_decode((string) json_encode($template, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

            // The lifetime travels inside the value (no by-reference capture),
            // and so does the moment a limiting block's rendering goes stale:
            // a later hit only knows how much of the window is left from it.
            return [
                'ttl' => $window,
                'limitedUntil' => $limited ? now()->getTimestamp() + $window : null,
                'template' => $plain,
            ];
        }, static fn (array $entry): int => $entry['ttl']);

        $limit = $entry['limitedUntil'] === null ? null : $entry['limitedUntil'] - now()->getTimestamp();
        $rendered = [];

        foreach ($entry['template'] as $part) {
            if ($part['live'] === false) {
                $rendered[] = $part['rendered'];

                continue;
            }

            $type = $this->registry->resolveActive($part['type']);

            if ($type === null) {
                continue;
            }

            // A live block is rendered now, so its limit counts from now.
            if ($type instanceof LimitsCacheTtl) {
                $live = $type->cacheTtlFor($part['data'], $ttl);
                $limit = $limit === null ? $live : min($limit, $live);
            }

            $rendered[] = $this->renderOne($type, $part['data']);
        }

        if ($limit !== null) {
            GuestPageCache::limitTtl(request(), $limit);
        }

        return $rendered;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{key: string, component: string, props: array<string, mixed>}
     */
    private function renderOne(BlockType $type, array $data): array
    {
        return [
            'key' => $type->key(),
            'component' => $type->component(),
            'props' => $type instanceof ResolvesBlockProps
                ? $type->resolve($data)
                : $type->dataClass()::from($data)->toArray(),
        ];
    }
}
