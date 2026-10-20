<?php

declare(strict_types=1);

namespace Konventix\Platform\Theming;

use Illuminate\Support\Facades\Cache;
use Konventix\Platform\Models\Theme;
use Throwable;

/**
 * A theme's CSS by content hash, for the public stylesheet route (step-5
 * R65): the stored CSS, or compiled once on a miss and cached forever under
 * the hash (a new document is a new hash). Moved out of
 * `ThemeStylesheetController` unchanged; the controller found the row
 * through `PublicThemesQuery` first.
 */
final readonly class StylesheetCache
{
    public function __construct(private CompileThemeStylesheet $compile) {}

    public function cssFor(Theme $row, string $hash): string
    {
        return Cache::rememberForever(
            "theme-css:{$row->getKey()}:{$hash}",
            fn (): string => $this->load($row, $hash),
        );
    }

    /**
     * The row's bytes, compiled first when the row has none. Aborts with 404
     * (nothing cached) when the compile fails or yields another hash.
     */
    private function load(Theme $row, string $hash): string
    {
        if ($row->css !== null) {
            return $row->css;
        }

        try {
            $row = $this->compile->handle($row);
        } catch (Throwable $e) {
            report($e);

            abort(404);
        }

        abort_if($row->css === null || $row->css_hash !== $hash, 404);

        return $row->css;
    }
}
