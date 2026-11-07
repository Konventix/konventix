<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Models\Brand;

/**
 * #735: production runs the token API with MCP off, so a read of personal
 * data through `/v1` is recorded too: token, issuer, endpoint, count; never
 * the data.
 */
function personalReadFixture(array $permissions): array
{
    [$operator, $token, $secret] = apiTokenFor($permissions);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    return [$token, $secret];
}

it('records a personal-data read through the token API without its content', function (): void {
    [$token, $secret] = personalReadFixture(['platform.import-data']);

    $this->getJson(apiUrl('brands/sxlan/imports/accounts?source=secret-source-name'), apiHeaders($secret))->assertOk();

    $entry = DB::table('audit_log_entries')->where('action', 'extensibility.api.personal-data-read')->sole();

    expect($entry->actor_type)->toBe('api_token')
        ->and($entry->actor_id)->toBe((string) $token->getKey())
        ->and($entry->context)->toContain('api.v1.imports.accounts.index')->toContain('"count":0')
        ->and($entry->context)->not->toContain('secret-source-name');
});

it('records no read that was refused or that carries no personal data', function (): void {
    [, $secret] = personalReadFixture(['platform.view-brands']);

    $this->getJson(apiUrl('brands/sxlan/imports/accounts?source=x'), apiHeaders($secret))->assertForbidden();
    $this->getJson(apiUrl('brands'), apiHeaders($secret))->assertOk();

    expect(DB::table('audit_log_entries')->where('action', 'extensibility.api.personal-data-read')->count())->toBe(0);
});
