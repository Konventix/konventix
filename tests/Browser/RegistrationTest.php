<?php

declare(strict_types=1);

use Konventix\Admission\Models\Admission;
use Konventix\Identity\Models\User;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * Registering for an event through the public form (#754). A free type, so
 * nothing is paid: the visitor submits, is taken to their own registration,
 * and their ticket exists.
 */
it('registers for an event through the public form', function (): void {
    $this->withBrand();

    $type = RegistrationType::factory()
        ->settlement(RegistrationSettlement::Free)
        ->create(['name' => 'Community Day']);

    $visitor = User::factory()->create();
    $this->actingAs($visitor);

    $page = browserOpen(browserUrl("/events/{$type->event_id}/register/{$type->id}"));

    $page->assertSee('Community Day')
        ->assertSee('This registration is free.')
        ->fill('billingRecipientName', 'Ada Lovelace')
        ->fill('billingEmail', 'ada@example.test');
    browserPress($page, 'Submit registration');

    // The server answers while the test waits on the page, so look at the
    // page first and at the database after.
    $page->assertPathBeginsWith('/my/registrations/')
        ->assertSee('Community Day')
        ->assertNoJavaScriptErrors();

    $registration = Registration::query()->where('registrant_user_id', $visitor->getKey())->sole();

    $page->assertPathIs("/my/registrations/{$registration->getKey()}");

    expect($registration->status->value)->toBe('confirmed')
        ->and(Admission::query()->where('registration_id', $registration->getKey())->count())->toBe(1);
});
