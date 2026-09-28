<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions\Concerns;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Brands\BrandContext;

/**
 * Hands an event to `DB::afterCommit()` (.ai/rules/src.md): it fires at the
 * outermost commit and is dropped on rollback. The ambient brand is captured
 * now and restored around the deferred dispatch, because a wrapping caller's
 * own `withBrand()` block may have put the previous brand back by then —
 * the same shape as Admission's `CheckInFromConsole::announce()`.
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
