<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Identity\Actions\SaveConsoleOidcRoleMappings;
use Konventix\Identity\Data\ConsoleOidcRoleMappingData;
use Konventix\Identity\Data\ConsoleOidcRoleMappingsData;
use Konventix\Identity\Models\ConsoleOidcRoleMapping;
use Konventix\Identity\Queries\ConsoleOidcRoleMappingsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;

/**
 * The console's group-to-role mapping through the token API (#742), the
 * mapping half of Settings > Console sign-in (`Admin\ConsoleSsoSettingsController`)
 * over the same Query and Action. A mapping hands a role to whoever signs in
 * with the group, so `SaveConsoleOidcRoleMappings` refuses a role whose
 * capabilities the caller does not hold. The identity provider's settings
 * (issuer, client secret) are not here.
 */
final class ConsoleSsoMappingApiController
{
    #[Endpoint(summary: 'List the console sign-in group to role mapping')]
    #[Returns(shape: [['group' => 'string', 'roleId' => 'string']])]
    public function show(ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->answer($dispatcher);
    }

    #[Endpoint(summary: 'Replace the console sign-in group to role mapping; a new line needs a role whose capabilities the token holds', errors: ['validation_failed'], request: ConsoleOidcRoleMappingsData::class)]
    #[Returns(shape: [['group' => 'string', 'roleId' => 'string']])]
    public function update(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        // The capability before the body, as the console's page does: 403, never a validation answer.
        $dispatcher->assertAllowed(SaveConsoleOidcRoleMappings::class);
        $dispatcher->dispatch(SaveConsoleOidcRoleMappings::class, ConsoleOidcRoleMappingsData::validateAndCreate($request->all()));

        return $this->answer($dispatcher);
    }

    private function answer(ActionDispatcher $dispatcher): JsonResponse
    {
        $mappings = $dispatcher->query(ConsoleOidcRoleMappingsQuery::class)->orderBy('group')->orderBy('created_at')->get();

        return response()->json(['data' => array_map(
            fn (ConsoleOidcRoleMapping $mapping): array => ConsoleOidcRoleMappingData::ofModel($mapping)->toArray(),
            $mappings->all(),
        )]);
    }
}
