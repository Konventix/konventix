<?php

declare(strict_types=1);

use Konventix\Messaging\Actions\UpdateBrandMailSettings;
use Konventix\Messaging\Data\MailSettingsData;
use Konventix\Messaging\Sending\MessageAlreadyLogged;
use Konventix\Messaging\Sending\ResolveBrandTimezone;
use Konventix\Messaging\Sending\SendAnnouncementTestMail;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Messaging\Sending\SummariseMailWave;
use Konventix\Platform\Brands\BrandTimezones;
use Konventix\Platform\Models\Brand;

/**
 * ADR-0015 step 1, ruling R2: the send API and its readers are services, not
 * operations performed for an actor, so they live in `Sending` and the
 * `Actions` namespace holds only what the guard demands of it. The move is
 * mechanical; these tests pin where the classes are and that the platform
 * contract resolves to the Messaging resolver.
 */
it('holds the send API and its readers in Konventix\\Messaging\\Sending, not in Actions', function (string $class): void {
    expect(class_exists('Konventix\\Messaging\\Sending\\'.$class))->toBeTrue()
        ->and(class_exists('Konventix\\Messaging\\Actions\\'.$class))->toBeFalse()
        ->and(file_exists(base_path('app-modules/messaging/src/Sending/'.$class.'.php')))->toBeTrue()
        ->and(file_exists(base_path('app-modules/messaging/src/Actions/'.$class.'.php')))->toBeFalse();
})->with([
    'SendMessage',
    'MessageAlreadyLogged',
    'ResolveBrandTimezone',
    'SummariseMailWave',
    'SendAnnouncementTestMail',
]);

it('resolves the platform BrandTimezones contract to the Messaging resolver', function (): void {
    expect(app(BrandTimezones::class))->toBeInstanceOf(ResolveBrandTimezone::class);
});

it('keeps resolving the contract to the Messaging resolver after a worker forgets its scoped bindings', function (): void {
    app()->forgetScopedInstances();

    expect(app(BrandTimezones::class))->toBeInstanceOf(ResolveBrandTimezone::class);
});

it('answers a brand\'s own timezone through the contract, and the application zone without a settings row', function (): void {
    $brand = $this->withBrand();
    $other = Brand::factory()->create();

    app(UpdateBrandMailSettings::class)->handle((string) $brand->getKey(), new MailSettingsData(
        fromName: 'Test Brand',
        fromAddress: 'no-reply@example.test',
        replyTo: null,
        timezone: 'Europe/Berlin',
    ));

    $zones = app(BrandTimezones::class);

    expect($zones->for((string) $brand->getKey()))->toBe('Europe/Berlin')
        ->and($zones->for((string) $other->getKey()))->toBe((string) config('app.timezone'))
        ->and($zones->for((string) $brand->getKey()))->toBe(app(ResolveBrandTimezone::class)->handle((string) $brand->getKey()));
});

it('still builds the other send-API classes from the container', function (): void {
    foreach ([SendMessage::class, MessageAlreadyLogged::class, SummariseMailWave::class, SendAnnouncementTestMail::class] as $class) {
        expect(app($class))->toBeInstanceOf($class);
    }
});
