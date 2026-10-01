<?php

declare(strict_types=1);

use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Models\Brand;

it('registers a TSV of existing entities idempotently', function (): void {
    $brand = Brand::factory()->create(['slug' => 'sxlan']);
    $file = tempnam(sys_get_temp_dir(), 'refs');
    file_put_contents($file, "identity.account\tuser:973\t01JTESTENTITY0000000000009\ncommerce.order\tpurchase:560\t01JTESTENTITY0000000000010\n");

    $this->artisan('platform:register-external-references', ['--source' => 'eventula', '--brand' => 'sxlan', '--file' => $file])
        ->expectsOutputToContain('2 registered, 0 already present, 0 conflicts')->assertSuccessful();
    $this->artisan('platform:register-external-references', ['--source' => 'eventula', '--brand' => 'sxlan', '--file' => $file])
        ->expectsOutputToContain('0 registered, 2 already present, 0 conflicts')->assertSuccessful();

    expect(app(ExternalReferences::class)->find('eventula', 'commerce.order', 'purchase:560', $brand->id))->toBe('01JTESTENTITY0000000000010');
});
