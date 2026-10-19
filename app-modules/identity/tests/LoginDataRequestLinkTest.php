<?php

declare(strict_types=1);

use Konventix\Platform\Models\Operator;

/**
 * #532: the login page points a person without an account, or without
 * access to it, at the public data-request form — on brand hosts, where the
 * form lives, and not on the console.
 */
it('offers the data-request link on a brand host', function (): void {
    $this->withBrand();

    $this->get(route('login'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('canRequestData', true));
});

it('does not offer it on the console host', function (): void {
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.datarequest.test'])->save();

    $this->get('http://admin.datarequest.test/login')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('canRequestData', false));
});
