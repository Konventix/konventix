<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Platform\Models\Brand;

/**
 * Step-5 R70: the operator zone is the operator's — its cards are offered
 * to operator users only, and the count tiles are gone.
 */
it('offers operator-zone cards to an operator user and to no brand user', function (): void {
    [$operator, $admin] = dashboardConsoleOperator(['messaging.manage-sender-identity', 'compliance.view-subject-requests'], 'admin.opzone.test');
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $brandUser = brandConsoleUser($brand, ['platform.access-admin', 'messaging.manage-sender-identity']);

    $this->actingAs($admin)->get('http://admin.opzone.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->missing('counts')
            ->where('operatorUser', true)
            ->where('cards', fn ($cards): bool => collect($cards)->contains('key', 'messaging.mail-quota')
                && collect($cards)->contains('key', 'compliance.subject-requests')));
    app()->forgetScopedInstances();

    $this->actingAs($brandUser)->get('http://admin.opzone.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('operatorUser', false)
            ->where('cards', fn ($cards): bool => ! collect($cards)->contains('zone', 'operator')));
});

it('keeps the system-links flag for an operator user who may read no operator card', function (): void {
    [, $opsOnly] = dashboardConsoleOperator(['platform.view-diagnostics'], 'admin.opzone-ops.test');

    $this->actingAs($opsOnly)->get('http://admin.opzone-ops.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('operatorUser', true)
            ->where('cards', fn ($cards): bool => ! collect($cards)->contains('zone', 'operator')));
});
