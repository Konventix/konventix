<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Mcp;

use Konventix\Extensibility\Http\Middleware\AuthenticateMcpToken;
use Laravel\Mcp\Server\Contracts\Method;
use Laravel\Mcp\Server\Pagination\CursorPaginator;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/**
 * `tools/list` for one person (#667, ADR-0096 amendment): `laravel/mcp`'s own
 * listing, over the tools `ToolVisibility` says the person can use.
 *
 * This replaces the library's method rather than using a tool's
 * `shouldRegister()`, because that hook also runs on `tools/call`: a tool the
 * filter hid would answer "Tool not found" instead of the endpoint's own
 * `forbidden`, every call would evaluate the filter for every tool, and a
 * filter bug would become a hard failure instead of a longer list. Here the
 * filter only ever shortens what is listed; a call is never touched by it.
 */
final class ListVisibleTools implements Method
{
    public function __construct(private readonly ToolVisibility $visibility) {}

    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        $principal = request()->attributes->get(AuthenticateMcpToken::PRINCIPAL);
        $tools = $principal instanceof McpPrincipal ? $this->visibility->filter($context->tools(), $principal) : collect();

        $paginator = new CursorPaginator(
            items: $tools,
            perPage: $context->perPage($request->get('per_page')),
            cursor: $request->cursor(),
        );

        return JsonRpcResponse::result($request->id, $paginator->paginate('tools'));
    }
}
