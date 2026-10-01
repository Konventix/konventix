<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Konventix\Platform\Actions\CompileThemeStylesheet;
use Konventix\Platform\Models\Theme;
use Throwable;

/**
 * A theme's compiled stylesheet (ADR-0074, D-THM-05). Unauthenticated and
 * brand-agnostic like the media route: a theme stylesheet is the same
 * public styling every visitor of the brand already receives, and the
 * console preview needs it on the admin host.
 *
 * The URL carries the content hash, so the answer is cached for a year. A
 * hash that is not the row's current one is a 404, never the current
 * bytes: serving other content under an immutable URL would poison every
 * cache on the way (plan "Resolved" 18).
 *
 * The bytes live on the row (`themes.css`) and are kept in the application
 * cache (the default store) under the theme and its hash, so they can
 * never be stale and a served stylesheet costs no database read again. A
 * row without bytes yet (written before the stylesheet moved into the
 * database) is compiled on the spot: the bytes are a pure function of the
 * theme, so serving them when the fresh hash is the requested one poisons
 * nothing.
 */
final class ThemeStylesheetController
{
    public function __invoke(CompileThemeStylesheet $compile, string $theme, string $hash): Response
    {
        $row = Theme::query()->find($theme);

        abort_if($row === null || $row->css_hash !== $hash, 404);

        $css = Cache::rememberForever(
            "theme-css:{$row->getKey()}:{$hash}",
            fn (): string => $this->load($compile, $row, $hash),
        );

        return response($css, 200, [
            'Content-Type' => 'text/css; charset=utf-8',
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }

    /**
     * The row's bytes, compiled first when the row has none. Aborts with 404
     * (nothing cached) when the compile fails or yields another hash.
     */
    private function load(CompileThemeStylesheet $compile, Theme $row, string $hash): string
    {
        if ($row->css !== null) {
            return $row->css;
        }

        try {
            $row = $compile->handle($row);
        } catch (Throwable $e) {
            report($e);

            abort(404);
        }

        abort_if($row->css === null || $row->css_hash !== $hash, 404);

        return $row->css;
    }
}
