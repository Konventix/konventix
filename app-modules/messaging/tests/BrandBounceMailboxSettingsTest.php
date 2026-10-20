<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Messaging\Models\MailBounce;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * #562 §8.3: a brand with its own SMTP can bring its own bounce mailbox.
 * The IMAP password never reaches the page, is reused only for the same
 * server and username (D11), and goes with the transport (D10).
 * `brandBounce*` helpers are scoped to this file.
 */
function brandBounceOperator(): Operator
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.bounce-settings.test'])->save();

    return $operator;
}

/**
 * @param  array<string, mixed>  $bounce
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function brandBouncePayload(array $bounce = [], array $overrides = []): array
{
    return [
        'fromName' => 'SXLan Crew',
        'fromAddress' => 'crew@sxlan.example',
        'replyTo' => null,
        'timezone' => null,
        'useCustomTransport' => true,
        'smtpHost' => 'smtp.sxlan.example',
        'smtpPort' => 587,
        'smtpUsername' => 'crew',
        'smtpPassword' => 'smtp-secret',
        'smtpScheme' => null,
        'useBounceMailbox' => true,
        'bounce' => [
            'address' => 'bounces@sxlan.example',
            'verp' => true,
            'imapHost' => 'imap.sxlan.example',
            'imapPort' => 993,
            'imapEncryption' => 'ssl',
            'imapUsername' => 'bounces',
            'imapPassword' => 'imap-secret',
            'imapFolder' => 'INBOX',
            ...$bounce,
        ],
        ...$overrides,
    ];
}

function brandBounceUrl(Brand $brand, string $suffix = ''): string
{
    return 'http://admin.bounce-settings.test/admin/mail-settings/'.$brand->getKey().$suffix;
}

/** @return array<string, mixed>|null */
function brandBounceStored(Brand $brand): ?array
{
    return BrandMailSettings::withoutBrandScope()->where('brand_id', $brand->getKey())->sole()->bounce;
}

it('stores a complete bounce mailbox encrypted and audits which fields changed, never a value', function (): void {
    $operator = brandBounceOperator();
    $brand = Brand::factory()->for($operator)->create();
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-sender-identity']);

    $this->actingAs($admin)->put(brandBounceUrl($brand), brandBouncePayload())->assertRedirect()->assertSessionHasNoErrors();

    $raw = (string) DB::table('messaging_brand_settings')->where('brand_id', $brand->getKey())->value('bounce');
    $audit = DB::table('audit_log_entries')->where('action', 'messaging.bounce-mailbox.saved')->sole();

    expect(brandBounceStored($brand))->toMatchArray([
        'address' => 'bounces@sxlan.example',
        'imap_host' => 'imap.sxlan.example',
        'imap_password' => 'imap-secret',
        'imap_folder' => 'INBOX',
    ])
        ->and($raw)->not->toContain('imap-secret')
        ->and(json_decode((string) $audit->context, true))->toMatchArray(['scope' => $brand->getKey(), 'password_changed' => true])
        ->and((string) $audit->context)->not->toContain('imap-secret')
        ->and((string) $audit->context)->not->toContain('bounces@sxlan.example');
});

it('shows the mailbox without its password, and the operator mailbox state', function (): void {
    $operator = brandBounceOperator();
    $brand = Brand::factory()->for($operator)->create();
    BrandMailSettings::factory()->create(['brand_id' => $brand->getKey(), 'transport' => ['transport' => 'smtp'], 'bounce' => messagingBrandBounce()]);
    messagingConfigureOperatorMailbox();
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-sender-identity']);

    $response = $this->actingAs($admin)->get(brandBounceUrl($brand, '/edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/mail-settings/Edit')
            ->where('settings.useBounceMailbox', true)
            ->where('settings.bounce.imapHost', 'imap.brand.example')
            ->where('settings.bounce.imapPassword', null)
            ->where('settings.hasBounceImapPassword', true)
            ->where('operatorMailboxConfigured', true)
            ->where('recentBounces', null));

    expect(json_encode($response->viewData('page')))->not->toContain('brand-secret');
});

it('lists the brand\'s recent bounces only for a reader of the message log', function (): void {
    $operator = brandBounceOperator();
    $brand = Brand::factory()->for($operator)->create();
    $other = Brand::factory()->for($operator)->create();
    foreach ([[$brand, now()->subDay()], [$brand, now()->subDays(31)], [$other, now()]] as [$owner, $at]) {
        $bounce = MailBounce::factory()->make(['received_at' => $at]);
        $bounce->brand_id = $owner->getKey();
        $bounce->save();
    }
    $reader = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-sender-identity', 'messaging.view-message-log']);

    $this->actingAs($reader)->get(brandBounceUrl($brand, '/edit'))
        ->assertInertia(fn (AssertableInertia $page) => $page->has('recentBounces', 1));
});

it('keeps the stored password only for the same server and username (D11)', function (): void {
    $operator = brandBounceOperator();
    $brand = Brand::factory()->for($operator)->create();
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-sender-identity']);
    $this->actingAs($admin)->put(brandBounceUrl($brand), brandBouncePayload())->assertSessionHasNoErrors();

    $this->actingAs($admin)->put(brandBounceUrl($brand), brandBouncePayload(['imapPassword' => null, 'imapFolder' => 'Bounces']))->assertSessionHasNoErrors();

    expect(brandBounceStored($brand)['imap_password'])->toBe('imap-secret')
        ->and(brandBounceStored($brand)['imap_folder'])->toBe('Bounces');

    $this->actingAs($admin)->put(brandBounceUrl($brand), brandBouncePayload(['imapPassword' => null, 'imapHost' => 'imap.attacker.example']))
        ->assertSessionHasErrors(['bounce.imapPassword' => 'Enter the password again when you change the server or the username.']);

    expect(brandBounceStored($brand)['imap_host'])->toBe('imap.sxlan.example');
});

it('drops the bounce mailbox, password included, with the transport or the toggle (D10)', function (array $overrides): void {
    $operator = brandBounceOperator();
    $brand = Brand::factory()->for($operator)->create();
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-sender-identity']);
    $this->actingAs($admin)->put(brandBounceUrl($brand), brandBouncePayload())->assertSessionHasNoErrors();

    $this->actingAs($admin)->put(brandBounceUrl($brand), brandBouncePayload(overrides: $overrides))->assertSessionHasNoErrors();

    expect(brandBounceStored($brand))->toBeNull();
})->with([
    'own SMTP off' => [['useCustomTransport' => false]],
    'mailbox toggle off' => [['useBounceMailbox' => false]],
]);

it('requires address, server, username and a password for a new mailbox', function (): void {
    $operator = brandBounceOperator();
    $brand = Brand::factory()->for($operator)->create();
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-sender-identity']);

    $this->actingAs($admin)->put(brandBounceUrl($brand), brandBouncePayload(['address' => null, 'imapHost' => '', 'imapUsername' => null]))
        ->assertSessionHasErrors(['bounce.address', 'bounce.imapHost', 'bounce.imapUsername']);

    $this->actingAs($admin)->put(brandBounceUrl($brand), brandBouncePayload(['imapPassword' => null]))
        ->assertSessionHasErrors(['bounce.imapPassword']);
});

it('refuses hostile mailbox input as field errors', function (array $bounce, string $field): void {
    $operator = brandBounceOperator();
    $brand = Brand::factory()->for($operator)->create();
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-sender-identity']);

    $this->actingAs($admin)->put(brandBounceUrl($brand), brandBouncePayload($bounce))->assertSessionHasErrors(['bounce.'.$field]);

    expect(BrandMailSettings::withoutBrandScope()->where('brand_id', $brand->getKey())->exists())->toBeFalse();
})->with([
    'a quote in the folder' => [['imapFolder' => 'INBOX" DELETE "INBOX'], 'imapFolder'],
    'a newline in the folder' => [['imapFolder' => "INBOX\r\nA1 LOGOUT"], 'imapFolder'],
    'no encryption outside local' => [['imapEncryption' => 'none'], 'imapEncryption'],
    'a port in the host' => [['imapHost' => 'imap.sxlan.example:143'], 'imapHost'],
    'a VERP local part over 26' => [['address' => str_repeat('b', 27).'@sxlan.example'], 'address'],
]);

it('tests the typed mailbox read-only and answers every failure alike', function (): void {
    $operator = brandBounceOperator();
    $brand = Brand::factory()->for($operator)->create();
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-sender-identity']);
    $fake = messagingFakeInbox();

    $this->actingAs($admin)->postJson(brandBounceUrl($brand, '/bounce-test'), brandBouncePayload()['bounce'])
        ->assertOk()
        ->assertJson(['ok' => true, 'message' => 'Connected: folder "INBOX" holds 0 messages.']);

    expect($fake->opens[0]['readOnly'])->toBeTrue();

    $fake->failures = [];
    foreach (array_keys($fake->inboxes) as $key) {
        $fake->failOpen($key, 'auth');
    }

    $this->actingAs($admin)->postJson(brandBounceUrl($brand, '/bounce-test'), brandBouncePayload()['bounce'])
        ->assertOk()
        ->assertJson(['ok' => false, 'message' => 'The connection test failed. Check server, port, encryption, credentials and folder.']);
});

it('refuses the test without the capability before validating, 404s a sibling brand, and throttles', function (): void {
    $operator = brandBounceOperator();
    $a = Brand::factory()->for($operator)->create(['slug' => 'bb-a']);
    $b = Brand::factory()->for($operator)->create(['slug' => 'bb-b']);
    messagingFakeInbox();
    $without = messagingConsoleUser($operator, ['platform.access-admin']);
    $brandUser = brandConsoleUser($a, ['platform.access-admin', 'messaging.manage-sender-identity']);

    $this->actingAs($without)->postJson(brandBounceUrl($a, '/bounce-test'), ['imapPort' => 'not-a-port'])->assertForbidden();
    $this->actingAs($brandUser)->postJson(brandBounceUrl($b, '/bounce-test'), ['imapPort' => 'not-a-port'])->assertNotFound();

    // A fresh person: the throttle counts per user, and the 404 above used one attempt.
    $tester = brandConsoleUser($a, ['platform.access-admin', 'messaging.manage-sender-identity']);

    foreach (range(1, 10) as $attempt) {
        $this->actingAs($tester)->postJson(brandBounceUrl($a, '/bounce-test'), brandBouncePayload()['bounce'])->assertOk();
    }

    $this->actingAs($tester)->postJson(brandBounceUrl($a, '/bounce-test'), brandBouncePayload()['bounce'])->assertStatus(429);
});

it('never opens a connection with the stored password for another server or username (D11, R4)', function (array $changed): void {
    $operator = brandBounceOperator();
    $brand = Brand::factory()->for($operator)->create();
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-sender-identity']);
    $this->actingAs($admin)->put(brandBounceUrl($brand), brandBouncePayload())->assertSessionHasNoErrors();
    $fake = messagingFakeInbox();

    $this->actingAs($admin)->postJson(brandBounceUrl($brand, '/bounce-test'), brandBouncePayload(['imapPassword' => null, ...$changed])['bounce'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['imapPassword']);

    expect($fake->opens)->toBe([]);
})->with([
    'another server' => [['imapHost' => 'imap.attacker.example']],
    'another username' => [['imapUsername' => 'someone-else']],
]);

it('tests with the stored password for the same server and username', function (): void {
    $operator = brandBounceOperator();
    $brand = Brand::factory()->for($operator)->create();
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-sender-identity']);
    $this->actingAs($admin)->put(brandBounceUrl($brand), brandBouncePayload())->assertSessionHasNoErrors();
    $fake = messagingFakeInbox();

    $this->actingAs($admin)->postJson(brandBounceUrl($brand, '/bounce-test'), brandBouncePayload(['imapPassword' => null])['bounce'])
        ->assertOk();

    expect($fake->opens)->toHaveCount(1);
});

it('refuses a non-ASCII bounce address as a field error', function (): void {
    $operator = brandBounceOperator();
    $brand = Brand::factory()->for($operator)->create();
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-sender-identity']);

    $this->actingAs($admin)->put(brandBounceUrl($brand), brandBouncePayload(['address' => 'bounces@exämple.de']))
        ->assertSessionHasErrors(['bounce.address']);
});

it('never flashes a typed IMAP or SMTP password into the session when the save is refused', function (): void {
    $operator = brandBounceOperator();
    $brand = Brand::factory()->for($operator)->create();
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-sender-identity']);

    $this->actingAs($admin)
        ->put(brandBounceUrl($brand), brandBouncePayload(['imapPassword' => 'imap-never-flash-me', 'imapFolder' => 'bad"folder'], ['smtpPassword' => 'smtp-never-flash-me']))
        ->assertSessionHasErrors(['bounce.imapFolder']);

    expect(json_encode(session()->all()))->not->toContain('imap-never-flash-me')
        ->and(json_encode(session()->all()))->not->toContain('smtp-never-flash-me');
});

it('refuses the toggle on without any mailbox values instead of silently dropping the mailbox', function (): void {
    $operator = brandBounceOperator();
    $brand = Brand::factory()->for($operator)->create();
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-sender-identity']);

    $this->actingAs($admin)->put(brandBounceUrl($brand), [...brandBouncePayload(), 'bounce' => null])
        ->assertSessionHasErrors(['bounce.address']);
});
