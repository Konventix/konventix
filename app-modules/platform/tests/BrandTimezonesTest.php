<?php

declare(strict_types=1);

use Konventix\Platform\Brands\ApplicationBrandTimezones;
use Konventix\Platform\Brands\BrandTimezones;

it('answers the application time zone for any brand by default', function (): void {
    config(['app.timezone' => 'Europe/Berlin']);

    expect((new ApplicationBrandTimezones)->for('01JBRANDWITHNOZONE0000000'))->toBe('Europe/Berlin');
});

it('binds the contract so Platform code can ask without importing a module', function (): void {
    // Messaging rebinds this to its per-brand resolver (Task 2); what is
    // pinned here is only that something answers a zone name.
    expect(app(BrandTimezones::class))->toBeInstanceOf(BrandTimezones::class)
        ->and(app(BrandTimezones::class)->for('01JBRANDWITHNOZONE0000000'))->toBeString()->not->toBe('');
});
