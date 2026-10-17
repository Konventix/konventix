<?php

declare(strict_types=1);

namespace Konventix\Support\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Slots\SlotRegistry;

/**
 * What other modules put above the report form, read when the dialog opens.
 * Support names the slot `support.form.before` and nothing about who
 * contributes to it (ADR-0004). The answer depends on the viewer, so it is
 * never stored by a cache. The admin host has no brand, so it answers 404
 * there: the dialog is a brand-host feature.
 */
final class FormSlotsController
{
    public function __invoke(SlotRegistry $slots, BrandContext $brandContext): JsonResponse
    {
        abort_if($brandContext->id() === null, 404);

        return response()
            ->json(['slots' => $slots->for('support.form.before')
                ->map(static fn (array $contribution): array => ['component' => $contribution['component'], 'props' => $contribution['props']])
                ->values()
                ->all()])
            ->header('Cache-Control', 'private, no-store');
    }
}
