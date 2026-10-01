<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Konventix\Platform\Actions\CompileThemeStylesheet;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Storage\DiskResolver;
use Throwable;

/**
 * A theme's generated stylesheet (ADR-0074, D-THM-05). Unauthenticated and
 * brand-agnostic like the media route: a theme file is the same public
 * styling every visitor of the brand already receives, and the console
 * preview needs it on the admin host.
 *
 * The URL carries the content hash, so the answer is cached for a year. A
 * hash that is not the row's current one is a 404, never the current
 * bytes: serving other content under an immutable URL would poison every
 * cache on the way (plan "Resolved" 18).
 *
 * A file that is gone from its disk (a local media disk the migrate Job
 * could not share, a brand bucket changed or cleared, a lost object) heals
 * here: the bytes are a pure function of the theme, so recompiling and
 * serving them when the fresh hash is the requested one poisons nothing.
 *
 * The bytes are kept in the application cache (the default store) under
 * the theme and its hash, so they can never be stale: once served, a file
 * costs no disk round trip again — a slow or broken bucket must not hold
 * the render-blocking link of every first page view (final review I1). A
 * failed heal is remembered for a minute, during which the answer is a
 * plain 404 and the page falls back.
 */
final class ThemeStylesheetController
{
    /** How long a failed heal is remembered before the next request may retry it. */
    private const int HEAL_FAILURE_TTL_SECONDS = 60;

    public function __invoke(DiskResolver $disks, CompileThemeStylesheet $compile, string $theme, string $hash): Response
    {
        $row = Theme::query()->find($theme);

        abort_if($row === null || $row->css_hash !== $hash || $row->css_disk === null || $row->css_path === null, 404);

        $css = Cache::rememberForever(
            "theme-css:{$row->getKey()}:{$hash}",
            fn (): string => $this->load($disks, $compile, $row, $hash),
        );

        return response($css, 200, [
            'Content-Type' => 'text/css; charset=utf-8',
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }

    /**
     * The bytes from the disk, healed when they are gone. Aborts with 404
     * (nothing cached) when neither works, and remembers a failed heal so a
     * broken bucket is not recompiled and written to on every request.
     */
    private function load(DiskResolver $disks, CompileThemeStylesheet $compile, Theme $row, string $hash): string
    {
        $failedKey = "theme-css-heal-failed:{$row->getKey()}:{$hash}";

        abort_if(Cache::has($failedKey), 404);

        $css = $this->read($disks, (string) $row->css_disk, (string) $row->css_path);

        if ($css !== null) {
            return $css;
        }

        try {
            $row = $compile->handle($row);
        } catch (Throwable $e) {
            report($e);

            $row = null;
        }

        $css = $row !== null && $row->css_hash === $hash && $row->css_disk !== null && $row->css_path !== null
            ? $this->read($disks, $row->css_disk, $row->css_path)
            : null;

        if ($css === null) {
            Cache::put($failedKey, true, self::HEAL_FAILURE_TTL_SECONDS);

            abort(404);
        }

        return $css;
    }

    private function read(DiskResolver $disks, string $disk, string $path): ?string
    {
        try {
            if (! $disks->exists($disk)) {
                return null;
            }

            $filesystem = $disks->filesystem($disk);

            return $filesystem->exists($path) ? (string) $filesystem->get($path) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
