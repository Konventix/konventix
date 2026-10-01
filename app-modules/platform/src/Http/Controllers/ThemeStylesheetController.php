<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers;

use Illuminate\Http\Response;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Storage\DiskResolver;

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
 */
final class ThemeStylesheetController
{
    public function __invoke(DiskResolver $disks, string $theme, string $hash): Response
    {
        $row = Theme::query()->find($theme);

        abort_if($row === null || $row->css_hash !== $hash || $row->css_disk === null || $row->css_path === null, 404);
        abort_unless($disks->exists($row->css_disk), 404);

        $filesystem = $disks->filesystem($row->css_disk);

        abort_unless($filesystem->exists($row->css_path), 404);

        return response((string) $filesystem->get($row->css_path), 200, [
            'Content-Type' => 'text/css; charset=utf-8',
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }
}
