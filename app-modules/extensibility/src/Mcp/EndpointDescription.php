<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Mcp;

use Illuminate\Routing\Route;
use Konventix\Extensibility\OpenApi\OpenApiGenerator;
use LogicException;

/**
 * What an MCP tool takes, derived from the `/v1` endpoint it stands for
 * (D-MCP-05: schema from the endpoint's Data classes through the same
 * generator that publishes `docs/api/openapi.json`, never written by hand).
 *
 * One flat argument object: the path parameters (`brand`, ...), the query
 * parameters, the JSON body's properties, `dryRun` where the endpoint can run
 * dry and `idempotencyKey` on a POST. `where` says where each argument goes
 * when the endpoint is called.
 */
final class EndpointDescription
{
    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @param  list<string>  $required
     * @param  array<string, string>  $where  path, query, body, header or dryRun
     * @param  array<string, array<string, mixed>>  $defs
     */
    private function __construct(
        public readonly string $method,
        public readonly string $uri,
        public readonly string $summary,
        public readonly array $properties,
        public readonly array $required,
        public readonly array $where,
        public readonly array $defs,
        public readonly bool $bodyAsWhole,
        /** @var list<string> path arguments that are also sent in the body */
        public readonly array $mirrored = [],
    ) {}

    public static function of(Route $route, OpenApiGenerator $generator): self
    {
        ['method' => $method, 'operation' => $operation, 'schemas' => $schemas] = $generator->describe($route);

        $properties = [];
        $required = [];
        $where = [];
        $used = [];

        $mirrored = [];

        $add = function (string $name, array $schema, string $in, bool $isRequired) use (&$properties, &$required, &$where, &$mirrored): void {
            // A path parameter the body repeats (`static-pages/{slug}` + `slug`): one argument, sent to both places.
            if (isset($properties[$name]) && $where[$name] === 'path' && $in === 'body') {
                $mirrored[] = $name;

                return;
            }

            // `dryRun` may be sent in the query or the body (DryRun reads the merged input); one argument serves both.
            if (isset($properties[$name]) && ($name === 'dryRun' || ($in === 'query' && $where[$name] === 'query'))) {
                return;
            }

            if (isset($properties[$name])) {
                throw new LogicException("The MCP tool for [{$name}] has the argument twice (route {$in}).");
            }

            $properties[$name] = $schema;
            $where[$name] = $in;

            if ($isRequired) {
                $required[] = $name;
            }
        };

        foreach ($operation['parameters'] ?? [] as $parameter) {
            $schema = self::rewrite($parameter['schema'] ?? ['type' => 'string'], $used);

            if (isset($parameter['description'])) {
                // The OpenAPI text for `dryRun` explains the header and the body; a tool needs one line (#688).
                $schema['description'] = $parameter['name'] === 'dryRun' ? 'Preview: run in a rolled-back transaction, save nothing.' : $parameter['description'];
            }

            match ($parameter['in']) {
                'path' => $add($parameter['name'], $schema, 'path', true),
                'query' => $add($parameter['name'], $schema, $parameter['name'] === 'dryRun' ? 'dryRun' : 'query', (bool) ($parameter['required'] ?? false)),
                'header' => $add('idempotencyKey', ['type' => 'string', 'maxLength' => 255, 'description' => 'Same key and arguments within 24 h: the first answer is returned.'], 'header', false),
                default => null,
            };
        }

        $bodyAsWhole = false;
        $body = $operation['requestBody']['content']['application/json']['schema'] ?? null;

        if (is_array($body)) {
            $resolved = isset($body['$ref']) ? ($schemas[basename($body['$ref'])] ?? []) : $body;

            if (($resolved['type'] ?? null) === 'object' && isset($resolved['properties']) && is_array($resolved['properties'])) {
                foreach ($resolved['properties'] as $name => $schema) {
                    $add((string) $name, self::rewrite($schema, $used), 'body', in_array($name, $resolved['required'] ?? [], true));
                }
            } else {
                $bodyAsWhole = true;
                $add('body', self::rewrite($body, $used), 'body', true);
            }
        }

        // Transitive closure of the referenced component schemas.
        $defs = [];
        $queue = array_keys($used);

        while ($queue !== []) {
            $name = array_shift($queue);

            if (isset($defs[$name]) || ! isset($schemas[$name])) {
                continue;
            }

            $nested = [];
            $defs[$name] = self::rewrite($schemas[$name], $nested);
            array_push($queue, ...array_keys($nested));
        }

        ksort($defs);

        return new self($method, $route->uri(), (string) ($operation['summary'] ?? ''), $properties, $required, $where, $defs, $bodyAsWhole, $mirrored);
    }

    /**
     * The JSON Schema of the tool's arguments, self-contained: component
     * references point into the schema's own `$defs`.
     *
     * @return array<string, mixed>
     */
    public function inputSchema(): array
    {
        $schema = [
            'type' => 'object',
            'properties' => $this->properties === [] ? new \stdClass : $this->properties,
            'additionalProperties' => false,
        ];

        if ($this->required !== []) {
            $schema['required'] = array_values(array_unique($this->required));
        }

        if ($this->defs !== []) {
            $schema['$defs'] = $this->defs;
        }

        return $schema;
    }

    public function hasDryRun(): bool
    {
        return in_array('dryRun', $this->where, true);
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @param  array<string, true>  $used
     * @return array<array-key, mixed>
     */
    private static function rewrite(array $schema, array &$used): array
    {
        foreach ($schema as $key => $value) {
            if ($key === '$ref' && is_string($value)) {
                $name = basename($value);
                $used[$name] = true;
                $schema[$key] = '#/$defs/'.$name;
            } elseif (is_array($value)) {
                $schema[$key] = self::rewrite($value, $used);
            }
        }

        return $schema;
    }
}
