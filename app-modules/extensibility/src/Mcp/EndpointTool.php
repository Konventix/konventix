<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Mcp;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Konventix\Extensibility\Http\Middleware\AuthenticateMcpToken;
use Konventix\Extensibility\OpenApi\OpenApiGenerator;
use Konventix\Platform\Mcp\McpToolSpec;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use LogicException;

/**
 * An MCP tool bound to a `/v1` endpoint (D-MCP-05). All behaviour — what it
 * takes, what it checks, what it does — is the endpoint's; see
 * `EndpointCaller`. This class only presents the endpoint to the protocol:
 * name, honest annotations and the input schema.
 */
class EndpointTool extends Tool
{
    /** @var array<string, EndpointDescription> process-wide: derived from code, identical for every request */
    private static array $descriptions = [];

    public function __construct(
        protected readonly McpToolSpec $spec,
        protected readonly EndpointCaller $caller,
    ) {}

    public function spec(): McpToolSpec
    {
        return $this->spec;
    }

    public function name(): string
    {
        return $this->spec->name;
    }

    public function title(): string
    {
        return $this->spec->title;
    }

    public function description(): string
    {
        $description = $this->describe();
        $text = $this->spec->description ?? $description->summary;
        $notes = [];

        if (isset($description->properties['brand'])) {
            $notes[] = 'Pass the brand slug as `brand` (see list_brands).';
        }

        if ($description->hasDryRun()) {
            $notes[] = 'Pass `dryRun: true` to preview the effect without saving anything.';
        }

        return trim($text.'. '.implode(' ', $notes));
    }

    /**
     * The hints are the spec's honest judgement of the Action (see
     * `McpToolSpec`), never a blanket default: a client may skip its
     * confirmation prompt for a read-only tool.
     *
     * @return array<string, mixed>
     */
    public function annotations(): array
    {
        $method = strtoupper($this->describe()->method);
        $readOnly = $method === 'GET';

        return array_filter([
            'readOnlyHint' => $readOnly,
            'destructiveHint' => $readOnly ? null : ($this->spec->destructive || $method === 'DELETE'),
            'idempotentHint' => $readOnly ? null : ($this->spec->idempotent ?? in_array($method, ['PUT', 'DELETE'], true)),
            'openWorldHint' => false,
        ], static fn (mixed $v): bool => $v !== null);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name(),
            'title' => $this->title(),
            'description' => $this->description(),
            'inputSchema' => $this->describe()->inputSchema(),
            'annotations' => $this->annotations(),
        ];
    }

    public function handle(Request $request): Response
    {
        $outer = request();
        $principal = $outer->attributes->get(AuthenticateMcpToken::PRINCIPAL);

        if (! $principal instanceof McpPrincipal) {
            return Response::error('{"code":"invalid_token","detail":"Not authenticated."}');
        }

        $outcome = $this->caller->call($this->spec, $this->describe(), $request->all(), $principal, $outer);

        return $outcome->isError ? Response::error($outcome->text) : Response::text($outcome->text);
    }

    private function describe(): EndpointDescription
    {
        return self::$descriptions[$this->spec->name] ??= EndpointDescription::of(
            Routes::getRoutes()->getByName($this->spec->route) instanceof Route
                ? Routes::getRoutes()->getByName($this->spec->route)
                : throw new LogicException("MCP tool [{$this->spec->name}] names the unknown route [{$this->spec->route}]."),
            app(OpenApiGenerator::class),
        );
    }
}
