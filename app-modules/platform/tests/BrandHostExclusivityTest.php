<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Konventix\Platform\Actions\CreateBrand;
use Konventix\Platform\Data\BrandData;
use Konventix\Platform\Models\Operator;

/**
 * ADR-0073 / ADR-0096: a host is exactly one of brand, console, API or MCP
 * host. A brand may not be given a host an operator already answers on.
 */
it('refuses a brand host that is an operator console, API or MCP host', function (string $column): void {
    $operator = Operator::factory()->create();
    $operator->forceFill([$column => 'taken.exclusive.test'])->save();

    $call = fn () => app(CreateBrand::class)->handle(
        $operator,
        new BrandData(name: 'X', slug: 'x-'.uniqid(), hosts: ['Taken.Exclusive.Test']),
    );

    expect($call)->toThrow(ValidationException::class);
})->with(['admin_host', 'api_host', 'mcp_host']);
