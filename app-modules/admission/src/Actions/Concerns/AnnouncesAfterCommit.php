<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions\Concerns;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Brands\BrandContext;

/**
 * Dispatches a domain event after the outermost commit, with whatever brand
 * was ambient restored around it (`.ai/rules/src.md`): a listener that reads
 * `BrandContext` must see the brand the Action ran under, and a rolled-back
 * Action must announce nothing. The console has no ambient brand (ADR-0029),
 * in which case the event goes out as it is.
 */
trait AnnouncesAfterCommit
{
    private function announce(object $event): void
    {
        $brand = app(BrandContext::class)->current();

        DB::afterCommit(static function () use ($event, $brand): void {
            if ($brand === null) {
                event($event);

                return;
            }

            app(BrandContext::class)->withBrand($brand, static function () use ($event): void {
                event($event);
            });
        });
    }
}
