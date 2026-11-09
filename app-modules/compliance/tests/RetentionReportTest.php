<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Konventix\Compliance\Models\RetentionClock;
use Konventix\Compliance\Models\RetentionRule;
use Konventix\Registration\Listeners\PruneBillingFields;
use Konventix\Registration\Models\Registration;

/**
 * #699: `compliance:retention-report` is what an operator reads before
 * switching a retention rule on: counts per brand, no names, nothing changed.
 */
it('counts what a proposed rule would clear, per brand, without reading anyone out', function (): void {
    $brand = $this->withBrand();

    $registration = Registration::factory()->withBillingParty()->create();
    RetentionClock::factory()->create([
        'brand_id' => $brand->getKey(),
        'event_id' => $registration->event_id,
        'concluded_at' => now()->subMonths(30),
    ]);

    expect(Artisan::call('compliance:retention-report', ['--category' => PruneBillingFields::CATEGORY]))->toBe(0);
    $output = Artisan::output();

    expect($output)->toContain(PruneBillingFields::CATEGORY)
        ->toContain((string) $brand->slug)
        ->toContain('none')
        ->not->toContain((string) $registration->billing_email)
        ->not->toContain((string) $registration->billing_recipient_name);

    // Dry run: the data is untouched and no rule was created.
    expect($registration->refresh()->billing_email)->not->toBeNull()
        ->and(RetentionRule::query()->where('data_category', PruneBillingFields::CATEGORY)->exists())->toBeFalse();
});

it('reports a rule that exists with its own state and period', function (): void {
    $brand = $this->withBrand();

    $registration = Registration::factory()->withBillingParty()->create();
    RetentionClock::factory()->create([
        'brand_id' => $brand->getKey(),
        'event_id' => $registration->event_id,
        'concluded_at' => now()->subMonths(30),
    ]);
    RetentionRule::factory()->create([
        'brand_id' => null,
        'data_category' => PruneBillingFields::CATEGORY,
        'retention_months' => 18,
        'clock_start' => 'event_concluded',
        'active' => false,
    ]);

    Artisan::call('compliance:retention-report', ['--category' => PruneBillingFields::CATEGORY]);

    expect(Artisan::output())->toContain('inactive')->toContain('18');
});

it('shows zero when the event is still inside its period', function (): void {
    $brand = $this->withBrand();

    $registration = Registration::factory()->withBillingParty()->create();
    RetentionClock::factory()->create([
        'brand_id' => $brand->getKey(),
        'event_id' => $registration->event_id,
        'concluded_at' => now()->subMonths(2),
    ]);

    Artisan::call('compliance:retention-report', ['--category' => PruneBillingFields::CATEGORY, '--months' => 12]);

    expect(Artisan::output())->toContain('nothing elapsed');

    expect($registration->refresh()->billing_email)->not->toBeNull();
});

it('refuses a period below one month', function (): void {
    $this->artisan('compliance:retention-report', ['--months' => 0])->assertFailed();
});
