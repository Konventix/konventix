<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Actions\ReadImportSummary;
use Konventix\Platform\Authorization\ActionDispatcher;

final class ImportSummaryController
{
    public function __invoke(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $validated = $request->validate(['since' => ['sometimes', 'string', 'date']]);
        $since = CarbonImmutable::parse($validated['since'] ?? now()->subDay()->toIso8601String())->utc();

        return response()->json(['data' => $dispatcher->dispatch(ReadImportSummary::class, $request->attributes->get('brand'), $since)]);
    }
}
