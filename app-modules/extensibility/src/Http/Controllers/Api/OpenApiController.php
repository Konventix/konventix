<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Controllers\Api;

use Illuminate\Http\Response;
use Konventix\Extensibility\OpenApi\OpenApiGenerator;
use Konventix\Platform\Http\Api\Attributes\Endpoint;

/**
 * Serves the committed `docs/api/openapi.json`. It sits behind the normal
 * token stack: the API is not public yet (ADR-0073, the first consumers are
 * the operator's own scripts), so its description is not either.
 */
final class OpenApiController
{
    #[Endpoint(summary: 'The OpenAPI 3.1 description of this API')]
    public function __invoke(): Response
    {
        abort_unless(is_file(OpenApiGenerator::path()), 404);

        return response((string) file_get_contents(OpenApiGenerator::path()), 200, ['Content-Type' => 'application/json']);
    }
}
