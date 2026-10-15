<?php

declare(strict_types=1);

use Konventix\Platform\Slots\SlotRegistry;

/*
 * `GET /support/form-slots`: Support names the slot `support.form.before`
 * and nothing about who contributes to it (ADR-0004).
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
});

it('answers with the contributions to the slot and their props', function (): void {
    app(SlotRegistry::class)->add('support.form.before', 'support', 'support/ExampleHint', ['x' => 1]);

    $this->getJson('/support/form-slots')
        ->assertOk()
        ->assertJsonPath('slots.0.component', 'support/ExampleHint')
        ->assertJsonPath('slots.0.props.x', 1);
});

it('answers an empty list when nothing is registered', function (): void {
    $this->getJson('/support/form-slots')->assertOk()->assertExactJson(['slots' => []]);
});

it('is never stored by a cache', function (): void {
    expect($this->getJson('/support/form-slots')->headers->get('Cache-Control'))->toContain('no-store');
});

it('is not served on the admin host', function (): void {
    $this->getJson('http://admin.form-slots.test/support/form-slots')->assertNotFound();
});
