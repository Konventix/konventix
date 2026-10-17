<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;

/**
 * The privacy page lists what the site actually sets (#11): the cookie
 * registry's categories travel as a `cookieDeclarations` prop on the privacy policy
 * only, so the page and the cookie dialog describe the same declarations.
 */
it('hands the privacy page the declared cookies by category', function (): void {
    $this->withBrand();

    $policy = Policy::factory()->create(['slug' => 'privacy', 'name' => 'Privacy']);
    PolicyVersion::factory()->for($policy)->published()->create();

    $this->get('/policies/privacy')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('policies/Show')
            ->has('cookieDeclarations.necessary')
            ->has('cookieDeclarations.functional')
            ->where('cookieDeclarations.functional', fn ($cookies): bool => collect($cookies)->pluck('name')->contains('appearance')));
});

it('does not attach the cookie list to other policies', function (): void {
    $this->withBrand();

    $policy = Policy::factory()->terms()->create();
    PolicyVersion::factory()->for($policy)->published()->create();

    $this->get('/policies/terms')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->missing('cookieDeclarations'));
});

it('still answers 404 for a privacy policy without a published text', function (): void {
    $this->withBrand();

    Policy::factory()->create(['slug' => 'privacy', 'name' => 'Privacy']);

    $this->get('/policies/privacy')->assertNotFound();
});
