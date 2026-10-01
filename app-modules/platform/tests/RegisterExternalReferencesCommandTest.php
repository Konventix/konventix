<?php

declare(strict_types=1);

use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Models\Brand;

it('registers a TSV of existing entities idempotently', function (): void {
    $brand = Brand::factory()->create(['slug' => 'sxlan']);
    $file = tempnam(sys_get_temp_dir(), 'refs');
    file_put_contents($file, "identity.account\tuser:973\t01JTESTENTITY0000000000009\ncommerce.order\tpurchase:560\t01JTESTENTITY0000000000010\n");

    try {
        $this->artisan('platform:register-external-references', ['--source' => 'eventula', '--brand' => 'sxlan', '--file' => $file])
            ->expectsOutputToContain('2 registered, 0 already present, 0 conflicts')->assertSuccessful();
        $this->artisan('platform:register-external-references', ['--source' => 'eventula', '--brand' => 'sxlan', '--file' => $file])
            ->expectsOutputToContain('0 registered, 2 already present, 0 conflicts')->assertSuccessful();

        expect(app(ExternalReferences::class)->find('eventula', 'commerce.order', 'purchase:560', $brand->id))->toBe('01JTESTENTITY0000000000010');
    } finally {
        @unlink($file);
    }
});

it('skips blank and malformed lines and reports them', function (): void {
    $brand = Brand::factory()->create(['slug' => 'sxlan']);
    $file = tempnam(sys_get_temp_dir(), 'refs');
    file_put_contents($file, "identity.account\tuser:973\t01JTESTENTITY0000000000009\n\nidentity.account\tuser:974\nidentity.account\n");

    try {
        $this->artisan('platform:register-external-references', ['--source' => 'eventula', '--brand' => 'sxlan', '--file' => $file])
            ->expectsOutputToContain('1 registered, 0 already present, 0 conflicts, 2 malformed')->assertSuccessful();
    } finally {
        @unlink($file);
    }
});

it('fails when a reference conflicts with an existing entity', function (): void {
    $brand = Brand::factory()->create(['slug' => 'sxlan']);

    // Register a reference to entity A first
    app(ExternalReferences::class)->record('eventula', 'identity.account', 'user:973', $brand->id, '01JTESTENTITY0000000000009');

    // Try to register the same reference pointing to entity B
    $file = tempnam(sys_get_temp_dir(), 'refs');
    file_put_contents($file, "identity.account\tuser:973\t01JTESTENTITY0000000000010\n");

    try {
        $this->artisan('platform:register-external-references', ['--source' => 'eventula', '--brand' => 'sxlan', '--file' => $file])
            ->expectsOutputToContain('1 conflicts')->assertFailed();
    } finally {
        @unlink($file);
    }
});
