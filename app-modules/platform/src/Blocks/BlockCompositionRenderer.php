<?php

declare(strict_types=1);

namespace Konventix\Platform\Blocks;

use Konventix\Platform\Caching\BrandCache;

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
    /**
     * The block types whose resolved props do not depend on the viewer (no
     * user, session, role or consent read): only these are stored by
     * `renderCached()`. An ALLOW-list on purpose: a block type that is not
     * listed (a gallery the viewer may see, a form, a module's new block)
     * renders live on every request, so forgetting to classify a new type
     * costs speed, never a leak between viewers.
     */
    public const array VIEWER_INDEPENDENT = [
        'hero',
        'text',
        'cards',
        'social-links',
        'latest-news',
        'countdown',
        'event-hero',
        'sponsors',
        'sponsor-hero',
        'competition-prizes',
        'tickets-for-event',
    ];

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
     * Same output as `render()`. Block types on {@see self::VIEWER_INDEPENDENT}
     * are rendered once per window and brand version, per blocks/locale/URL
     * root (resolved blocks may build absolute URLs), and shared by every
     * viewer; any other type is stored as a placeholder and resolved live for
     * each request. A type that limits its own freshness
     * ({@see LimitsCacheTtl}) shortens the window.
     *
     * @param  iterable<int, array{type?: string, data?: array<string, mixed>}>  $blocks
     * @return list<array{key: string, component: string, props: array<string, mixed>}>
     */
    public function renderCached(int|string $brandId, iterable $blocks, int $ttl = 60): array
    {
        $blocks = is_array($blocks) ? $blocks : iterator_to_array($blocks, false);
        $key = 'blocks:'.sha1((string) json_encode($blocks)).':'.app()->getLocale().'@'.url('/');

        /** @var array{ttl: int, template: list<array{live: false, rendered: array{key: string, component: string, props: array<string, mixed>}}|array{live: true, type: string, data: array<string, mixed>}>} $entry */
        $entry = $this->cache->remember($brandId, $key, function () use ($blocks, $ttl): array {
            $template = [];
            $window = $ttl;

            foreach ($blocks as $block) {
                $type = $this->registry->resolveActive((string) ($block['type'] ?? ''));

                if ($type === null) {
                    continue;
                }

                /** @var array<string, mixed> $data */
                $data = $block['data'] ?? [];

                if (! in_array($type->key(), self::VIEWER_INDEPENDENT, true)) {
                    $template[] = ['live' => true, 'type' => $type->key(), 'data' => $data];

                    continue;
                }

                if ($type instanceof LimitsCacheTtl) {
                    $window = min($window, $type->cacheTtlFor($data, $ttl));
                }

                $template[] = ['live' => false, 'rendered' => $this->renderOne($type, $data)];
            }

            // Through JSON: resolved props may hold Data objects or dates, and only
            // plain arrays survive the cache's unserialize allowlist.
            $plain = json_decode((string) json_encode($template, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

            // The lifetime travels inside the value (no by-reference capture).
            return ['ttl' => $window, 'template' => $plain];
        }, static fn (array $entry): int => $entry['ttl']);
        $template = $entry['template'];

        $rendered = [];

        foreach ($template as $entry) {
            if ($entry['live'] === false) {
                $rendered[] = $entry['rendered'];

                continue;
            }

            $type = $this->registry->resolveActive($entry['type']);

            if ($type !== null) {
                $rendered[] = $this->renderOne($type, $entry['data']);
            }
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
