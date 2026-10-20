<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Platform\Models\Brand;

/**
 * Commerce's two "needs attention" items (step-5 §6, R71): Vorkasse past
 * due (warning, for those who may book the payment) and payments pending
 * (info, for those who see orders). The clock stands at 2026-10-17 12:00 UTC.
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
});

it('lists an overdue Vorkasse order as a warning to a person who may book payments', function (): void {
    [$operator, $booker] = dashboardConsoleOperator(['commerce.book-manual-payment', 'commerce.view-orders'], 'admin.dash-settle.test');
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'Settle A']);
    commerceAwaitingBankTransferOrder($brand, dueOn: '2026-10-10');

    $items = collect(dashboardAttentionFor($booker, 'admin.dash-settle.test'))->keyBy('key');

    expect($items)->toHaveKey('commerce.overdue.'.$brand->getKey())
        ->and($items['commerce.overdue.'.$brand->getKey()]['count'])->toBe(1)
        ->and($items['commerce.overdue.'.$brand->getKey()]['severity'])->toBe('warning')
        ->and($items['commerce.overdue.'.$brand->getKey()]['url'])->toContain('view=awaiting-settlement')
        ->and($items)->toHaveKey('commerce.pending.'.$brand->getKey())
        ->and($items['commerce.pending.'.$brand->getKey()]['severity'])->toBe('info');
});

it('leaves a not-yet-due order to the pending item and hides the overdue one from a viewer who cannot book', function (): void {
    [$operator, $viewer] = dashboardConsoleOperator(['commerce.view-orders'], 'admin.dash-settle.test');
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    commerceAwaitingBankTransferOrder($brand, dueOn: '2026-10-10');
    commerceAwaitingBankTransferOrder($brand, dueOn: '2026-11-10');

    $items = collect(dashboardAttentionFor($viewer, 'admin.dash-settle.test'))->keyBy('key');

    expect($items)->not->toHaveKey('commerce.overdue.'.$brand->getKey())
        ->and($items['commerce.pending.'.$brand->getKey()]['count'])->toBe(2);
});

it('shows nothing to a person who sees no orders', function (): void {
    [$operator, $nobody] = dashboardConsoleOperator([], 'admin.dash-settle.test');
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    commerceAwaitingBankTransferOrder($brand, dueOn: '2026-10-10');

    expect(collect(dashboardAttentionFor($nobody, 'admin.dash-settle.test'))->pluck('key')->filter(fn (string $key): bool => str_starts_with($key, 'commerce.'))->all())->toBe([]);
});

it('counts only the due orders as overdue for a booker, the not-yet-due one is pending only', function (): void {
    [$operator, $booker] = dashboardConsoleOperator(['commerce.book-manual-payment', 'commerce.view-orders'], 'admin.dash-settle.test');
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    commerceAwaitingBankTransferOrder($brand, dueOn: '2026-10-10');
    commerceAwaitingBankTransferOrder($brand, dueOn: '2026-11-10');

    $items = collect(dashboardAttentionFor($booker, 'admin.dash-settle.test'))->keyBy('key');

    expect($items['commerce.overdue.'.$brand->getKey()]['count'])->toBe(1)
        ->and($items['commerce.pending.'.$brand->getKey()]['count'])->toBe(2);
});

it('judges the due day in the brand\'s zone: past in Berlin after midnight there, still today in UTC', function (): void {
    // 23:30 UTC on the 17th is 01:30 on the 18th in Berlin.
    $this->travelTo(CarbonImmutable::parse('2026-10-17 23:30:00', 'UTC'));
    [$operator, $booker] = dashboardConsoleOperator(['commerce.book-manual-payment', 'commerce.view-orders'], 'admin.dash-settle.test');
    $berlin = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'Berlin']);
    $utc = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'Utc']);
    BrandMailSettings::factory()->create(['brand_id' => $berlin->getKey(), 'timezone' => 'Europe/Berlin']);
    BrandMailSettings::factory()->create(['brand_id' => $utc->getKey(), 'timezone' => 'UTC']);
    commerceAwaitingBankTransferOrder($berlin, dueOn: '2026-10-17');
    commerceAwaitingBankTransferOrder($utc, dueOn: '2026-10-17');

    $items = collect(dashboardAttentionFor($booker, 'admin.dash-settle.test'))->keyBy('key');

    expect($items)->toHaveKey('commerce.overdue.'.$berlin->getKey())
        ->and($items)->not->toHaveKey('commerce.overdue.'.$utc->getKey());
});
