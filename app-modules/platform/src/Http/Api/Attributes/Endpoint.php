<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Api\Attributes;

use Attribute;

/**
 * What the OpenAPI generator cannot read off a route: a one-line English
 * summary, the problem codes the endpoint itself can answer (the token-stack
 * answers 401, 403 and 429 for every route and need not be listed), the
 * request body and the query parameters.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Endpoint
{
    /**
     * @param  list<string>  $errors  problem codes, see OpenApiGenerator::PROBLEMS
     * @param  class-string|null  $request  a Data class describing the JSON body
     * @param  bool  $items  the body is `{items: [<request>...]}` (a batch import)
     * @param  array<string, string>  $requestShape  a body no Data class describes: property => type ('string', '?int', 'string[]', 'bool', 'object')
     * @param  array<string, string>  $multipart  a `multipart/form-data` body instead of JSON: field => type ('file' is a binary part; otherwise as `requestShape`), a trailing `!` marks it required
     * @param  string|null  $file  the answer is a file of this media type (a PDF, a CSV), not JSON: documented as a binary body
     * @param  array<string, string>  $query  query parameter => type, a trailing `!` marks it required
     */
    public function __construct(
        public string $summary,
        public array $errors = [],
        public ?string $request = null,
        public bool $items = false,
        public array $requestShape = [],
        public array $query = [],
        public array $multipart = [],
        public bool $noContent = false,
        public ?string $file = null,
    ) {}
}
