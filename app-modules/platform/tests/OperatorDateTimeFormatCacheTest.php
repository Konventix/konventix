<?php

declare(strict_types=1);

use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Enums\DateFormat;
use Konventix\Platform\Operators\OperatorDateTimeFormat;

beforeEach(function (): void {
    config(['cache.stores.brand-datetime' => ['driver' => 'array', 'serialize' => true], 'cache.brand_store' => 'brand-datetime']);
});

it('formats a date without asking for the operator after the first call', function (): void {
    $brand = $this->withBrand();
    $brand->operator->forceFill(['date_format' => DateFormat::YearMonthDay->value])->save();
    $at = now()->setDate(2026, 10, 13);

    queryBudgetQueries(fn () => app(OperatorDateTimeFormat::class)->date($at));
    $queries = queryBudgetQueries(function () use ($at): void {
        expect(app(OperatorDateTimeFormat::class)->date($at))->toBe('2026-10-13')
            ->and(app(OperatorDateTimeFormat::class)->dateTime($at))->toContain('2026-10-13');
    });

    expect(implode("\n", $queries))->not->toContain('"operators"');
});

it('shows an operator format change on the next call', function (): void {
    $brand = $this->withBrand();
    $brand->operator->forceFill(['date_format' => DateFormat::YearMonthDay->value])->save();
    $at = now()->setDate(2026, 10, 13);
    expect(app(OperatorDateTimeFormat::class)->date($at))->toBe('2026-10-13');

    $brand->operator->forceFill(['date_format' => DateFormat::DayMonthYear->value])->save();

    expect(app(OperatorDateTimeFormat::class)->date($at))->toBe('13.10.2026');
});

it('reads the only operator for a call without a brand once, and sees its change', function (): void {
    $brand = $this->withBrand();
    $brand->operator->forceFill(['date_format' => DateFormat::YearMonthDay->value])->save();
    app(BrandContext::class)->forget();
    $at = now()->setDate(2026, 10, 13);

    expect(app(OperatorDateTimeFormat::class)->date($at))->toBe('2026-10-13');
    $warm = queryBudgetQueries(fn () => app(OperatorDateTimeFormat::class)->date($at));
    expect($warm)->toBe([]);

    $brand->operator->forceFill(['date_format' => DateFormat::DayMonthYear->value])->save();
    expect(app(OperatorDateTimeFormat::class)->date($at))->toBe('13.10.2026');
});
