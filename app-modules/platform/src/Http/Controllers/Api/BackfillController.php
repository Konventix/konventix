<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Actions\RunBackfill;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;

final class BackfillController
{
    #[Endpoint(summary: 'Run a named backfill for a brand', errors: ['validation_failed'], requestShape: ['withState' => '?bool'])]
    #[Returns(shape: [])]
    public function __invoke(Request $request, string $name, ActionDispatcher $dispatcher): JsonResponse
    {
        return response()->json(['data' => $dispatcher->dispatch(
            RunBackfill::class, $request->attributes->get('brand'), $name, $request->boolean('withState'),
        )]);
    }
}
