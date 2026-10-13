<?php

declare(strict_types=1);

namespace Konventix\Platform\Frontend;

use Illuminate\Foundation\Vite;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;

/**
 * `Illuminate\Foundation\Vite` that renders a given entrypoint list once per
 * worker instead of on every request.
 *
 * Laravel's `__invoke` walks the import graph of the entrypoints through the
 * whole manifest and emits several hundred `modulepreload` tags per call; the
 * profile of 2026-10-13 put that at 36-51 % of a request's CPU. The result is a
 * pure function of the manifest, the build directory, the entrypoints, the
 * instance's configuration and the CSP nonce, so it is memoised here
 * (controller ruling, 0.24.2: the one exception to "no in-process caches" --
 * the value is deploy-immutable and 70 KB, a cache round trip would cost more
 * than it saves).
 *
 * - The nonce is never stored. A miss renders with an unguessable per-worker
 *   placeholder; every call, hit or miss, swaps the real nonce in. The nonce
 *   also sits inside the `preloadedAssets()` entries that feed the `Link`
 *   header (`AddLinkHeadersForPreloadedAssets`), so those are substituted too
 *   and merged into the instance exactly as the parent's
 *   `makePreloadTagForChunk` would have assigned them.
 * - The key carries the manifest identity (path, mtime, size), the build
 *   directory, the manifest filename, the entrypoints, nonce-or-not, the
 *   integrity key and the asset root (`asset()` is request-host dependent).
 * - Bypassed (parent called as is) in hot mode, when the manifest is missing,
 *   and whenever the output would depend on more than the key: a prefetch
 *   strategy (its script reads `preloadedAssets` accumulated earlier), a custom
 *   asset path resolver, or any script/style/preload attribute resolver.
 * - Bounded to {@see self::LIMIT} entries, oldest evicted first.
 */
final class MemoizedVite extends Vite
{
    public const LIMIT = 128;

    /** @var array<string, array{html: string, preloaded: array<string, array<int, string>>}> */
    private static array $memo = [];

    private static ?string $placeholder = null;

    public static function flushMemo(): void
    {
        self::$memo = [];
    }

    public static function memoSize(): int
    {
        return count(self::$memo);
    }

    /**
     * @param  string|string[]  $entrypoints
     * @param  string|null  $buildDirectory
     */
    public function __invoke($entrypoints, $buildDirectory = null)
    {
        $buildDirectory ??= $this->buildDirectory;

        if (! $this->memoisable($buildDirectory)) {
            return parent::__invoke($entrypoints, $buildDirectory);
        }

        $manifestPath = $this->manifestPath($buildDirectory);
        clearstatcache(true, $manifestPath);
        $mtime = filemtime($manifestPath);
        $size = filesize($manifestPath);

        $list = array_values(Arr::wrap($entrypoints));
        $nonce = $this->nonce;

        $key = hash('xxh128', json_encode([
            $manifestPath, $mtime, $size, $buildDirectory, $this->manifestFilename,
            $list, $nonce !== null, $this->integrityKey, $this->assetPath(''),
        ], JSON_THROW_ON_ERROR));

        if (! isset(self::$memo[$key])) {
            self::$memo[$key] = $this->render($entrypoints, $buildDirectory, $nonce !== null);

            if (count(self::$memo) > self::LIMIT) {
                array_shift(self::$memo);
            }
        }

        ['html' => $html, 'preloaded' => $preloaded] = self::$memo[$key];

        $placeholder = self::placeholder();

        foreach ($preloaded as $url => $attributes) {
            $this->preloadedAssets[$url] = $nonce === null
                ? $attributes
                : str_replace($placeholder, $nonce, $attributes);
        }

        return new HtmlString($nonce === null ? $html : str_replace($placeholder, $nonce, $html));
    }

    private function memoisable(string $buildDirectory): bool
    {
        return $this->prefetchStrategy === null
            && $this->assetPathResolver === null
            && $this->scriptTagAttributesResolvers === []
            && $this->styleTagAttributesResolvers === []
            && $this->preloadTagAttributesResolvers === []
            && ! $this->isRunningHot()
            && is_file($this->manifestPath($buildDirectory));
    }

    /**
     * Render through the parent with the placeholder nonce and an empty
     * preload list, so the delta the call adds can be stored; the instance's
     * own nonce and list are put back before returning.
     *
     * @param  string|string[]  $entrypoints
     * @return array{html: string, preloaded: array<string, array<int, string>>}
     */
    private function render($entrypoints, string $buildDirectory, bool $withNonce): array
    {
        $nonce = $this->nonce;
        $before = $this->preloadedAssets;

        $this->preloadedAssets = [];

        // A miss means the manifest identity is new to this worker: do not let
        // the parent's own static manifest cache serve the previous content.
        unset(self::$manifests[$this->manifestPath($buildDirectory)]);

        if ($withNonce) {
            $this->nonce = self::placeholder();
        }

        try {
            $html = parent::__invoke($entrypoints, $buildDirectory)->toHtml();
            $preloaded = $this->preloadedAssets;
        } finally {
            $this->nonce = $nonce;
            $this->preloadedAssets = $before;
        }

        return ['html' => $html, 'preloaded' => $preloaded];
    }

    private static function placeholder(): string
    {
        return self::$placeholder ??= 'vite-nonce-'.bin2hex(random_bytes(16));
    }
}
