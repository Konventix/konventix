<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Actions\ReadImportSummary;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;

final class ImportSummaryController
{
    #[Endpoint(summary: 'Summarise what imports changed since a time', errors: ['validation_failed'], query: ['since' => 'datetime'])]
    #[Returns(shape: [])]
    public function __invoke(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $validated = $request->validate(['since' => ['sometimes', 'string', 'date']]);
        $since = CarbonImmutable::parse($validated['since'] ?? now()->subDay()->toIso8601String())->utc();

        return response()->json(['data' => $dispatcher->dispatch(ReadImportSummary::class, $request->attributes->get('brand'), $since)]);
    }
}
