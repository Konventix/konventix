<?php

declare(strict_types=1);

namespace Konventix\Extensibility\OpenApi;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use InvalidArgumentException;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use LogicException;
use ReflectionMethod;

/**
 * The OpenAPI 3.1 description of `/v1`, generated from the registered routes,
 * the `#[Endpoint]` and `#[Returns]` attributes on their controller methods and
 * the Data classes they name. The output is deterministic (sorted paths and
 * schemas, no timestamps) so `api:openapi --check` can compare bytes.
 *
 * A `/v1` route whose controller method carries no `#[Endpoint]` fails the
 * generation: the description cannot silently miss an endpoint.
 */
final class OpenApiGenerator
{
    /**
     * Every problem code the API answers, with its status. The token stack's
     * codes (401, 403, 429) are added to every operation; the others are listed
     * per endpoint in `#[Endpoint(errors: [...])]`, or implied by the method.
     *
     * @var array<string, int>
     */
    public const array PROBLEMS = [
        'api_disabled' => 403,
        'dry_run_unsupported' => 400,
        'external_reference_conflict' => 409,
        'forbidden' => 403,
        'gross_mismatch' => 422,
        'http_409' => 409,
        'http_422' => 422,
        'idempotency_key_in_flight' => 409,
        'idempotency_key_reused' => 409,
        'in_use' => 409,
        'internal_error' => 500,
        'invalid_token' => 401,
        'money_limit_exceeded' => 403,
        'money_movement_unclear' => 409,
        'not_acceptable' => 406,
        'not_found' => 404,
        'quota_exhausted' => 422,
        'rate_limited' => 429,
        'registration_already_settled' => 409,
        'registration_not_imported' => 422,
        'validation_failed' => 422,
    ];

    private const array METHOD_ORDER = ['get', 'post', 'put', 'patch', 'delete'];

    public static function path(): string
    {
        return base_path('docs/api/openapi.json');
    }

    public function toJson(): string
    {
        return json_encode($this->generate(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * @return array<string, mixed>
     */
    public function generate(): array
    {
        $builder = new DataSchemaBuilder;
        $paths = [];
        $tags = [];

        foreach (Router::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'v1/')) {
                continue;
            }

            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }

                [$operation, $tag] = $this->operation($route, strtolower($method), $builder);
                // The literal uri minus the `v1` prefix: colon actions and `{x?}` kept as the router spells them.
                $path = '/'.substr($route->uri(), 3);
                $paths[$path][strtolower($method)] = $operation;
                $tags[$tag] = true;
            }
        }

        ksort($paths, SORT_STRING);
        foreach ($paths as &$item) {
            uksort($item, fn (string $a, string $b): int => array_search($a, self::METHOD_ORDER, true) <=> array_search($b, self::METHOD_ORDER, true));
        }
        unset($item);

        ksort($tags, SORT_STRING);

        $schemas = ['BatchItemResult' => $this->batchItemResult(), 'Problem' => $this->problem()] + $builder->schemas();
        ksort($schemas, SORT_STRING);

        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'Konventix API',
                'version' => '1',
                'description' => 'The operator API. Every request carries a bearer token; errors are RFC 9457 `application/problem+json` with a `code`. Lists are cursor-paginated (`limit` up to 200); batches take up to 500 items.',
            ],
            'servers' => [[
                'url' => 'https://{apiHost}/v1',
                'variables' => ['apiHost' => ['default' => 'api.example.org', 'description' => 'The operator\'s API host.']],
            ]],
            'tags' => array_map(fn (string $name): array => ['name' => $name], array_keys($tags)),
            'security' => [['bearer' => []]],
            'paths' => $paths,
            'components' => [
                'securitySchemes' => ['bearer' => ['type' => 'http', 'scheme' => 'bearer', 'description' => 'An API token (`kvx_...`).']],
                'schemas' => $schemas,
            ],
        ];
    }

    /**
     * One route's operation and the component schemas it references, for the
     * MCP tool that stands for it (ADR-0096): the tool's input schema is
     * built from the very description `/v1` publishes, so the two cannot
     * disagree about a parameter.
     *
     * @return array{method: string, operation: array<string, mixed>, schemas: array<string, mixed>}
     */
    public function describe(Route $route): array
    {
        $method = strtolower(collect($route->methods())->first(fn (string $m): bool => $m !== 'HEAD'));
        $builder = new DataSchemaBuilder;
        [$operation] = $this->operation($route, $method, $builder);

        return ['method' => $method, 'operation' => $operation, 'schemas' => $builder->schemas()];
    }

    /**
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function operation(Route $route, string $method, DataSchemaBuilder $builder): array
    {
        [$class, $name] = $this->controller($route);
        $reflection = new ReflectionMethod($class, $name);
        $endpoint = ($reflection->getAttributes(Endpoint::class)[0] ?? null)?->newInstance()
            ?? throw new LogicException("The /v1 route [{$route->uri()}] ({$class}::{$name}) has no #[Endpoint] attribute.");
        $returns = ($reflection->getAttributes(Returns::class)[0] ?? null)?->newInstance();
        $dryRunSafe = (bool) ($route->defaults['dryRunSafe'] ?? false);

        $operation = [
            'operationId' => $this->operationId($route, $method),
            'summary' => $endpoint->summary,
            'tags' => [$tag = explode('\\', $class)[1] ?? 'Api'],
            'security' => [['bearer' => []]],
        ];

        $parameters = $this->parameters($route, $endpoint, $returns, $method, $dryRunSafe);
        if ($parameters !== []) {
            $operation['parameters'] = $parameters;
        }

        $body = $this->requestBody($endpoint, $builder);
        if ($body !== null) {
            $operation['requestBody'] = $body;
        }

        $operation['responses'] = $this->responses($endpoint, $returns, $builder, $method, $dryRunSafe, $route);

        return [$operation, $tag];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function controller(Route $route): array
    {
        $action = $route->getActionName();

        if (! str_contains($action, '@')) {
            return [$action, '__invoke'];
        }

        [$class, $method] = explode('@', $action, 2);

        return [$class, $method];
    }

    private function operationId(Route $route, string $method): string
    {
        $name = $route->getName();

        return $name !== null ? (string) preg_replace('/^api\.v1\./', '', $name) : $method.'.'.$route->uri();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parameters(Route $route, Endpoint $endpoint, ?Returns $returns, string $method, bool $dryRunSafe): array
    {
        $parameters = [];

        foreach ($route->parameterNames() as $name) {
            $parameter = ['name' => $name, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']];

            if ($name === 'brand') {
                $parameter['description'] = 'The brand slug.';
            }

            $parameters[] = $parameter;
        }

        foreach ($endpoint->query as $name => $type) {
            $required = str_ends_with($type, '!');
            $parameters[] = ['name' => $name, 'in' => 'query', 'required' => $required, 'schema' => $this->typeSchema(rtrim($type, '!'))];
        }

        if ($returns?->list) {
            $parameters[] = ['name' => 'limit', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200]];
            $parameters[] = ['name' => 'cursor', 'in' => 'query', 'required' => false, 'description' => 'The cursor from `links.next`.', 'schema' => ['type' => 'string']];
        }

        if ($dryRunSafe) {
            $parameters[] = ['name' => 'dryRun', 'in' => 'query', 'required' => false, 'description' => 'Run the request in a transaction that is rolled back; the answer carries `Konventix-Dry-Run: true`. May also be sent as `dryRun` in the JSON body.', 'schema' => ['type' => 'boolean']];
        }

        if ($method === 'post') {
            $parameters[] = ['name' => 'Idempotency-Key', 'in' => 'header', 'required' => false, 'description' => 'Replays the stored answer for the same key and body within 24 hours.', 'schema' => ['type' => 'string', 'maxLength' => 255]];
        }

        return $parameters;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function requestBody(Endpoint $endpoint, DataSchemaBuilder $builder): ?array
    {
        if ($endpoint->multipart !== []) {
            return ['required' => true, 'content' => ['multipart/form-data' => ['schema' => $this->multipartSchema($endpoint->multipart)]]];
        }

        if ($endpoint->request !== null) {
            $ref = $builder->ref($endpoint->request);
            $schema = $endpoint->items
                ? ['type' => 'object', 'required' => ['items'], 'properties' => ['items' => ['type' => 'array', 'maxItems' => 500, 'items' => $ref]]]
                : $ref;
        } elseif ($endpoint->requestShape !== []) {
            $schema = $this->shapeSchema($endpoint->requestShape);
        } else {
            return null;
        }

        return ['required' => true, 'content' => ['application/json' => ['schema' => $schema]]];
    }

    /**
     * A form body: a `file` field is a binary part, the rest are scalars.
     *
     * @param  array<string, string>  $fields
     * @return array<string, mixed>
     */
    private function multipartSchema(array $fields): array
    {
        $properties = [];
        $required = [];

        foreach ($fields as $name => $type) {
            if (str_ends_with($type, '!')) {
                $required[] = $name;
            }

            $type = rtrim($type, '!');
            $properties[$name] = $type === 'file' ? ['type' => 'string', 'format' => 'binary'] : $this->typeSchema($type);
        }

        return ['type' => 'object', ...($required === [] ? [] : ['required' => $required]), 'properties' => $properties];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function responses(Endpoint $endpoint, ?Returns $returns, DataSchemaBuilder $builder, string $method, bool $dryRunSafe, Route $route): array
    {
        $responses = [];

        if ($endpoint->noContent) {
            $responses['204'] = ['description' => 'No content.'];
        } elseif ($endpoint->file !== null) {
            $responses['200'] = ['description' => 'The file.', 'content' => [$endpoint->file => ['schema' => ['type' => 'string', 'format' => 'binary']]]];
        } elseif ($returns === null) {
            // JSON the controller does not build as an envelope (a stored document, the description itself).
            $responses['200'] = ['description' => 'Success.', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]];
        } else {
            $responses[(string) $returns->status] = [
                'description' => $returns->status === 201 ? 'Created.' : 'Success.',
                'content' => ['application/json' => ['schema' => $this->envelope($returns, $builder)]],
            ];
        }

        $codes = ['invalid_token', 'forbidden', 'api_disabled', 'rate_limited', ...$endpoint->errors];

        if ($method === 'post') {
            array_push($codes, 'idempotency_key_in_flight', 'idempotency_key_reused');
        }

        if (! $dryRunSafe && $method !== 'get') {
            $codes[] = 'dry_run_unsupported';
        }

        if ($route->parameterNames() !== [] && ! in_array('not_found', $codes, true)) {
            $codes[] = 'not_found';
        }

        $byStatus = [];
        foreach (array_unique($codes) as $code) {
            $status = self::PROBLEMS[$code] ?? throw new InvalidArgumentException("Unknown problem code [$code] on {$route->uri()}.");
            $byStatus[$status][] = $code;
        }

        foreach ($byStatus as $status => $statusCodes) {
            sort($statusCodes, SORT_STRING);
            $responses[(string) $status] = [
                'description' => 'Problem: '.implode(', ', array_map(fn (string $c): string => "`$c`", $statusCodes)).'.',
                'content' => ['application/problem+json' => ['schema' => ['$ref' => '#/components/schemas/Problem']]],
            ];
        }

        ksort($responses, SORT_STRING);

        return $responses;
    }

    /**
     * @return array<string, mixed>
     */
    private function envelope(Returns $returns, DataSchemaBuilder $builder): array
    {
        if ($returns->batch) {
            return ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/BatchItemResult']]]];
        }

        $payload = match (true) {
            $returns->data !== null => $builder->ref($returns->data),
            array_is_list($returns->shape) && $returns->shape !== [] => ['type' => 'array', 'items' => $this->shapeSchema($returns->shape[0])],
            $returns->shape !== [] => $this->shapeSchema($returns->shape),
            default => ['type' => 'object'],
        };

        if (! $returns->list) {
            $schema = ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => $payload]];

            if ($returns->extra !== []) {
                $schema['properties'] += $this->shapeSchema($returns->extra)['properties'];
            }

            return $schema;
        }

        return [
            'type' => 'object',
            'required' => ['data', 'meta', 'links'],
            'properties' => [
                'data' => ['type' => 'array', 'items' => $payload],
                'meta' => ['type' => 'object', 'required' => ['count'], 'properties' => ['count' => ['type' => 'integer']]],
                'links' => ['type' => 'object', 'required' => ['next'], 'properties' => ['next' => ['type' => ['string', 'null'], 'format' => 'uri']]],
            ],
        ];
    }

    /**
     * A hand-written shape: property => type string, a nested map for an
     * object, or a one-element list holding the map of an array's items. Open
     * on purpose (see `Returns`).
     *
     * @param  array<array-key, mixed>  $shape
     * @return array<string, mixed>
     */
    private function shapeSchema(array $shape): array
    {
        $properties = [];

        foreach ($shape as $name => $type) {
            $properties[$name] = match (true) {
                is_array($type) && array_is_list($type) => ['type' => 'array', 'items' => $this->shapeSchema($type[0])],
                is_array($type) => $this->shapeSchema($type),
                default => $this->typeSchema($type),
            };
        }

        return ['type' => 'object', 'properties' => $properties];
    }

    /**
     * @return array<string, mixed>
     */
    private function typeSchema(string $type): array
    {
        $nullable = str_starts_with($type, '?');
        $type = ltrim($type, '?');

        if (str_ends_with($type, '[]')) {
            return $this->maybeNull(['type' => 'array', 'items' => $this->typeSchema(substr($type, 0, -2))], $nullable);
        }

        $schema = match ($type) {
            'string' => ['type' => 'string'],
            'int' => ['type' => 'integer'],
            'number' => ['type' => 'number'],
            'bool' => ['type' => 'boolean'],
            'datetime' => ['type' => 'string', 'format' => 'date-time'],
            'object' => ['type' => 'object'],
            default => throw new InvalidArgumentException("Unknown shape type [$type]."),
        };

        return $this->maybeNull($schema, $nullable);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function maybeNull(array $schema, bool $nullable): array
    {
        if ($nullable) {
            $schema['type'] = [$schema['type'], 'null'];
        }

        return $schema;
    }

    /**
     * Mirrors `Konventix\Platform\Imports\BatchItemResult::toArray()`.
     *
     * @return array<string, mixed>
     */
    private function batchItemResult(): array
    {
        return [
            'type' => 'object',
            'required' => ['index', 'status'],
            'properties' => [
                'index' => ['type' => 'integer', 'description' => 'Position of the item in the request.'],
                'status' => ['type' => 'string', 'enum' => ['created', 'existing', 'failed']],
                'id' => ['type' => 'string', 'description' => 'The entity id, absent when the item failed.'],
                'reference' => ['type' => 'string', 'description' => 'The external reference the item carried.'],
                'problem' => [
                    'type' => 'object',
                    'description' => 'Present when the item failed.',
                    'required' => ['status', 'code', 'detail'],
                    'properties' => [
                        'status' => ['type' => 'integer'],
                        'code' => $this->codeSchema(),
                        'detail' => ['type' => 'string'],
                    ],
                ],
                'meta' => ['type' => 'object', 'description' => 'Per-item counts some endpoints report beside the status.'],
            ],
        ];
    }

    /**
     * The known codes, but open: a masked or framework error carries
     * `http_<status>` for any status, and new codes must not break clients.
     *
     * @return array<string, mixed>
     */
    private function codeSchema(): array
    {
        $codes = array_keys(self::PROBLEMS);
        sort($codes, SORT_STRING);

        return ['anyOf' => [['type' => 'string', 'enum' => $codes], ['type' => 'string', 'pattern' => '^http_\\d{3}$']]];
    }

    /**
     * @return array<string, mixed>
     */
    private function problem(): array
    {
        return [
            'type' => 'object',
            'description' => 'RFC 9457 problem details with a machine-readable `code`.',
            'required' => ['type', 'title', 'status', 'code'],
            'properties' => [
                'type' => ['type' => 'string', 'format' => 'uri'],
                'title' => ['type' => 'string'],
                'status' => ['type' => 'integer'],
                'detail' => ['type' => 'string'],
                'code' => $this->codeSchema(),
                'errors' => ['type' => 'object', 'description' => 'Validation messages by field.', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']]],
            ],
        ];
    }
}
