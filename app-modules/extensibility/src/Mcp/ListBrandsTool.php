<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Mcp;

use Illuminate\Support\Facades\Auth;
use Konventix\Extensibility\Http\Middleware\AuthenticateMcpToken;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\OperatorContext;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * `list_brands` (D-MCP: the brand is a tool argument, this shows what the
 * person may name). For someone holding an operator role it is the `/v1`
 * endpoint itself. For someone holding roles only on brands, the endpoint's
 * Query would answer an empty list (their reach is one brand at a time, named
 * per call), so this lists the brands where a role lets them into the console —
 * the same list the console's brand picker shows them, nothing more.
 */
final class ListBrandsTool extends EndpointTool
{
    public function handle(Request $request): Response
    {
        $outer = request();
        $principal = $outer->attributes->get(AuthenticateMcpToken::PRINCIPAL);
        $operator = app(OperatorContext::class)->current();

        if (! $principal instanceof McpPrincipal || $operator === null) {
            return Response::error('{"code":"invalid_token","detail":"Not authenticated."}');
        }

        $scope = app(ConsoleScope::class);
        $scope->resolve($operator, Auth::guard('mcp')->user());

        if ($scope->kind() !== ConsoleScope::KIND_BRAND) {
            return parent::handle($request);
        }

        $brands = Brand::query()->whereIn('id', $scope->enterableBrandIds())->with('domains')->orderBy('slug')->get();

        return Response::text((string) json_encode([
            'data' => $brands->map(static fn (Brand $brand): array => [
                'id' => $brand->getKey(),
                'slug' => $brand->slug,
                'name' => $brand->name,
                'domains' => $brand->domains->pluck('host')->values()->all(),
            ])->all(),
            'meta' => ['count' => $brands->count()],
            'nextCursor' => null,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
