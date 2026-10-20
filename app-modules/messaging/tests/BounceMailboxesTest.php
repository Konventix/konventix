<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Messaging\Bounces\BounceMailbox;
use Konventix\Messaging\Bounces\BounceMailboxes;
use Konventix\Messaging\Bounces\OperatorBounceMailboxSettings;
use Konventix\Messaging\Enums\SettingSource;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Messaging\Models\OperatorMailSetting;
use Konventix\Platform\Models\Brand;

/**
 * #562 A2, D9, D10: which bounce mailbox applies to a send, and which ones
 * the collector reads. `bounceMailboxes*` helpers are scoped to this file.
 */
function bounceMailboxesBrand(?array $transport, ?array $bounce, string $slug = 'bm-brand'): BrandMailSettings
{
    $brand = Brand::factory()->create(['slug' => $slug]);

    return BrandMailSettings::factory()->create([
        'brand_id' => $brand->getKey(),
        'transport' => $transport,
        'bounce' => $bounce,
    ]);
}

it('is off when nothing is configured', function (): void {
    expect(app(BounceMailboxes::class)->forSending(null))->toBeNull()
        ->and(app(BounceMailboxes::class)->all())->toBe([])
        ->and(app(OperatorBounceMailboxSettings::class)->configured())->toBeFalse();
});

it('builds the operator mailbox from the environment when it is complete', function (): void {
    messagingConfigureOperatorMailbox();

    $mailbox = app(BounceMailboxes::class)->forSending(null);

    expect($mailbox)->toBeInstanceOf(BounceMailbox::class)
        ->and($mailbox->owner)->toBe(BounceMailbox::OPERATOR)
        ->and($mailbox->label)->toBe('operator')
        ->and($mailbox->kind())->toBe('operator')
        ->and($mailbox->address)->toBe('bounces@mail.konventix.example')
        ->and($mailbox->verp)->toBeTrue()
        ->and($mailbox->port)->toBe(993)
        ->and($mailbox->folder)->toBe('INBOX');
});

it('counts a mailbox only when address, host, username and password all resolve', function (string $missing): void {
    messagingConfigureOperatorMailbox([$missing => '']);

    expect(app(BounceMailboxes::class)->forSending(null))->toBeNull();
})->with(['address', 'imap.host', 'imap.username', 'imap.password']);

it('treats an empty or whitespace-only environment value exactly like an unset one (MAIL_BOUNCE_ADDRESS="")', function (): void {
    messagingConfigureOperatorMailbox(['address' => '']);

    $settings = app(OperatorBounceMailboxSettings::class);

    expect($settings->source('bounce_address'))->toBe(SettingSource::None)
        ->and($settings->configured())->toBeFalse()
        ->and(app(BounceMailboxes::class)->all())->toBe([]);

    messagingConfigureOperatorMailbox(['address' => '  ', 'imap.host' => ' ', 'imap.username' => "\t"]);

    expect(app(BounceMailboxes::class)->forSending(null))->toBeNull()
        ->and(app(OperatorBounceMailboxSettings::class)->source('bounce_imap_host'))->toBe(SettingSource::None);
});

it('lets the console row win per field and reports where each value comes from', function (): void {
    messagingConfigureOperatorMailbox(['imap.folder' => '']);
    OperatorMailSetting::factory()->create([
        'bounce_imap_host' => 'imap.console.example',
        'bounce_imap_password' => 'console-secret',
        'bounce_verp' => false,
        'bounce_address' => '',
    ]);

    $settings = app(OperatorBounceMailboxSettings::class);
    $mailbox = $settings->mailbox();

    expect($mailbox?->host)->toBe('imap.console.example')
        ->and($mailbox?->verp)->toBeFalse()
        ->and($mailbox?->address)->toBe('bounces@mail.konventix.example')
        ->and($mailbox?->folder)->toBe('INBOX')
        ->and($settings->source('bounce_imap_host'))->toBe(SettingSource::Database)
        ->and($settings->source('bounce_address'))->toBe(SettingSource::Environment)
        ->and($settings->source('bounce_imap_folder'))->toBe(SettingSource::None);
});

it('treats a console password that no longer decrypts as unset', function (): void {
    messagingConfigureOperatorMailbox();
    OperatorMailSetting::factory()->create(['bounce_imap_password' => 'console-secret']);
    DB::table('messaging_operator_mail_settings')->update(['bounce_imap_password' => 'not-ciphertext']);

    $settings = app(OperatorBounceMailboxSettings::class);
    $settings->forget();

    expect($settings->hasDatabasePassword())->toBeFalse()
        ->and($settings->source('bounce_imap_password'))->toBe(SettingSource::Environment)
        ->and($settings->mailbox()?->password())->toBe('environment-secret');
});

it('refuses unencrypted IMAP outside local development', function (): void {
    messagingConfigureOperatorMailbox(['imap.encryption' => 'none']);

    expect(app(BounceMailboxes::class)->forSending(null))->toBeNull();

    app()->detectEnvironment(fn (): string => 'local');
    app()->forgetScopedInstances();

    expect(app(BounceMailboxes::class)->forSending(null)?->encryption)->toBe('none');
});

it('uses a brand\'s own mailbox only while it has its own transport (D10)', function (): void {
    messagingConfigureOperatorMailbox();
    $own = bounceMailboxesBrand(['transport' => 'smtp', 'host' => 'smtp.brand.example'], messagingBrandBounce(), 'bm-own');
    $ownWithout = bounceMailboxesBrand(['transport' => 'smtp', 'host' => 'smtp.other.example'], null, 'bm-own-none');
    $default = bounceMailboxesBrand(null, messagingBrandBounce(['imap_host' => 'imap.stale.example']), 'bm-default');

    $mailboxes = app(BounceMailboxes::class);

    expect($mailboxes->forSending($own)?->owner)->toBe($own->brand_id)
        ->and($mailboxes->forSending($own)?->label)->toBe('bm-own')
        ->and($mailboxes->forSending($own)?->kind())->toBe('brand')
        ->and($mailboxes->forSending($ownWithout))->toBeNull()
        ->and($mailboxes->forSending($default)?->owner)->toBe(BounceMailbox::OPERATOR);
});

it('collects every complete mailbox once, the operator\'s first', function (): void {
    messagingConfigureOperatorMailbox();
    bounceMailboxesBrand(['transport' => 'smtp'], messagingBrandBounce(), 'bm-a');
    // Same server, username and folder as the operator: one mailbox, read once.
    bounceMailboxesBrand(['transport' => 'smtp'], messagingBrandBounce([
        'imap_host' => 'IMAP.konventix.example', 'imap_username' => 'bounces', 'imap_password' => 'environment-secret',
    ]), 'bm-shared');
    bounceMailboxesBrand(null, messagingBrandBounce(['imap_host' => 'imap.dormant.example']), 'bm-dormant');

    $labels = array_map(fn (BounceMailbox $mailbox): string => $mailbox->label, app(BounceMailboxes::class)->all());

    expect($labels)->toBe(['operator', 'bm-a']);
});

it('never serialises a mailbox', function (): void {
    messagingConfigureOperatorMailbox();

    expect(fn () => serialize(app(BounceMailboxes::class)->forSending(null)))->toThrow(LogicException::class)
        ->and(print_r(app(BounceMailboxes::class)->forSending(null), true))->not->toContain('environment-secret');
});

it('never hands its password to json_encode, an array cast or var_export', function (): void {
    messagingConfigureOperatorMailbox();
    $mailbox = app(BounceMailboxes::class)->forSending(null) ?? throw new LogicException('operator mailbox incomplete');

    expect((string) json_encode($mailbox))->not->toContain('environment-secret')
        ->and(print_r((array) $mailbox, true))->not->toContain('environment-secret')
        ->and(var_export($mailbox, true))->not->toContain('environment-secret')
        ->and($mailbox->password())->toBe('environment-secret');
});

it('counts a bounce address that is not a plain ASCII e-mail address as missing', function (string $address): void {
    messagingConfigureOperatorMailbox(['address' => $address]);

    expect(app(BounceMailboxes::class)->forSending(null))->toBeNull()
        ->and(BounceMailbox::fromConfig(messagingBrandBounce(['address' => $address]), 'brand', 'bm-brand'))->toBeNull();
})->with(['bounces@', '@mail.konventix.example', 'bounces mail@konventix.example', 'bounçes@mail.konventix.example', 'bounces@mäil.konventix.example']);
