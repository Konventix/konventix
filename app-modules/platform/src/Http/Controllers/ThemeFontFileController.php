<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers;

use Illuminate\Http\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Queries\PublicThemeFontsQuery;
use Konventix\Platform\Storage\DiskResolver;

/**
 * A font of the operator's font list (D-THM-03): served by Konventix and
 * never by an external font service, same-origin with every page that
 * uses it, so no CORS rule is needed anywhere (plan "Resolved" 2). Same
 * caching and stale-hash rule as `ThemeStylesheetController`.
 */
final class ThemeFontFileController
{
    public function __invoke(DiskResolver $disks, ActionDispatcher $dispatcher, string $font, string $hash): Response
    {
        $row = $dispatcher->as(Actor::system('platform:public'))->query(PublicThemeFontsQuery::class)->find($font);

        abort_if($row === null || $row->file_hash !== $hash, 404);
        abort_unless($disks->exists($row->disk), 404);

        $filesystem = $disks->filesystem($row->disk);

        abort_unless($filesystem->exists($row->path), 404);

        return response((string) $filesystem->get($row->path), 200, [
            'Content-Type' => 'font/woff2',
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }
}
