<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Actions\UpdateOperatorSettings;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\Api\PlatformOperatorSettingsData;
use Konventix\Platform\Data\Api\PlatformOperatorSettingsInput;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Queries\OperatorQuery;

/**
 * The operator's own identity and the legal seller every invoice is issued
 * under (#741), over the console's `OperatorQuery` and `UpdateOperatorSettings`
 * (`platform.manage-operator`, operator-only), API-only. The switches for the
 * API and the MCP server are not part of it, in either direction.
 */
final class OperatorSettingsController
{
    #[Endpoint(summary: 'Show the operator\'s settings (legal seller, contact, formats, locale)')]
    #[Returns(data: PlatformOperatorSettingsData::class)]
    public function show(ActionDispatcher $dispatcher): JsonResponse
    {
        $operator = $dispatcher->query(OperatorQuery::class)->firstOrFail();

        return response()->json(['data' => PlatformOperatorSettingsData::ofModel($operator)->toArray()]);
    }

    #[Endpoint(summary: 'Replace the operator\'s settings; an invoice already issued keeps the seller it was issued with', errors: ['validation_failed'], request: PlatformOperatorSettingsInput::class)]
    #[Returns(data: PlatformOperatorSettingsData::class)]
    public function update(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $operator = $dispatcher->query(OperatorQuery::class)->firstOrFail();
        $input = PlatformOperatorSettingsInput::validateAndCreate($request->all());

        $operator = $dispatcher->dispatch(UpdateOperatorSettings::class, $operator, $input->toSettings($operator));

        return response()->json(['data' => PlatformOperatorSettingsData::ofModel($operator)->toArray()]);
    }
}
