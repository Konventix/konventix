<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers;

use Illuminate\Http\Response;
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
 */
final class ThemeStylesheetController
{
    public function __invoke(DiskResolver $disks, CompileThemeStylesheet $compile, string $theme, string $hash): Response
    {
        $row = Theme::query()->find($theme);

        abort_if($row === null || $row->css_hash !== $hash || $row->css_disk === null || $row->css_path === null, 404);

        $css = $this->read($disks, $row->css_disk, $row->css_path);

        if ($css === null) {
            try {
                $row = $compile->handle($row);
            } catch (Throwable $e) {
                report($e);

                abort(404);
            }

            abort_if($row->css_hash !== $hash || $row->css_disk === null || $row->css_path === null, 404);

            $css = $this->read($disks, $row->css_disk, $row->css_path);
        }

        abort_if($css === null, 404);

        return response($css, 200, [
            'Content-Type' => 'text/css; charset=utf-8',
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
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
