<?php

declare(strict_types=1);

use Carbon\Carbon;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Settlement\DeferredDueDay;
use Konventix\Messaging\Actions\UpdateBrandMailSettings;
use Konventix\Messaging\Data\MailSettingsData;

/**
 * The one reading of a transfer's due day (#372): a calendar date counted in
 * the brand's own zone, shared by the pay pages and the overdue gauge.
 */
it('counts today and the end of the due day in the brand zone, not in UTC', function (): void {
    $brand = $this->withBrand();
    app(UpdateBrandMailSettings::class)->handle($brand->id, new MailSettingsData(
        fromName: 'Test Brand',
        fromAddress: 'no-reply@example.test',
        replyTo: null,
        timezone: 'Europe/Berlin',
    ));

    // 23:30 UTC on the 5th is already 01:30 on the 6th in Berlin (CEST).
    $this->travelTo(Carbon::parse('2026-10-05 23:30:00', 'UTC'));

    $dueDay = app(DeferredDueDay::class);
    $order = Order::factory()->create(['settlement_due_on' => '2026-10-05']);

    expect($dueDay->todayFor($order->brand_id))->toBe('2026-10-06')
        ->and($dueDay->hasPassed($order->brand_id, '2026-10-05'))->toBeTrue()
        ->and($dueDay->hasPassed($order->brand_id, '2026-10-06'))->toBeFalse()
        // 23:59:59 Berlin on the 5th is 21:59:59 UTC.
        ->and($dueDay->endsAt($order)->utc()->toDateTimeString())->toBe('2026-10-05 21:59:59');
});

it('reads a date-time string by its date only and gives a missing due day no end', function (): void {
    $this->withBrand();
    $this->travelTo(Carbon::parse('2026-10-05 12:00:00', 'UTC'));

    $dueDay = app(DeferredDueDay::class);
    $order = Order::factory()->create(['settlement_due_on' => null]);

    expect($dueDay->hasPassed($order->brand_id, '2026-10-05 00:00:00'))->toBeFalse()
        ->and($dueDay->hasPassed($order->brand_id, '2026-10-04 00:00:00'))->toBeTrue()
        ->and($dueDay->endsAt($order))->toBeNull();
});
