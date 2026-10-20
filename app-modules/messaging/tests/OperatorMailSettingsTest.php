<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Bounces\OperatorBounceMailboxSettings;
use Konventix\Messaging\Models\OperatorMailSetting;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * #562 §8.3: Mail settings › Bounce-Postfach des Betreibers. Operator users
 * only (R60), environment defaults with console overrides (ADR-0083 shape),
 * the password never shown and reused only for its own server (D11, R4).
 * `operatorBounce*` helpers are scoped to this file.
 */
function operatorBounceOperator(): Operator
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.bounce-operator.test'])->save();

    return $operator;
}

function operatorBounceUrl(string $suffix = ''): string
{
    return 'http://admin.bounce-operator.test/admin/mail-settings/operator'.$suffix;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function operatorBouncePayload(array $overrides = []): array
{
    return [
        'address' => null,
        'verp' => null,
        'imapHost' => null,
        'imapPort' => null,
        'imapEncryption' => null,
        'imapUsername' => null,
        'imapPassword' => null,
        'imapFolder' => null,
        ...$overrides,
    ];
}

function operatorBounceAdmin(Operator $operator): User
{
    return messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-sender-identity']);
}

it('refuses every entry point without the capability, before validating', function (): void {
    $user = messagingConsoleUser(operatorBounceOperator(), ['platform.access-admin']);

    $this->actingAs($user)->get(operatorBounceUrl())->assertForbidden();
    $this->actingAs($user)->put(operatorBounceUrl(), ['imapPort' => 'x'])->assertForbidden();
    $this->actingAs($user)->delete(operatorBounceUrl('/password'))->assertForbidden();
    $this->actingAs($user)->postJson(operatorBounceUrl('/test'), ['imapPort' => 'x'])->assertForbidden();
});

it('hides the page and the index card from a brand user', function (): void {
    $operator = operatorBounceOperator();
    $brand = Brand::factory()->for($operator)->create();
    $user = brandConsoleUser($brand, ['platform.access-admin', 'messaging.manage-sender-identity']);

    $this->actingAs($user)->get(operatorBounceUrl())->assertNotFound();
    $this->actingAs($user)->put(operatorBounceUrl(), operatorBouncePayload())->assertForbidden();
    $this->actingAs($user)->get('http://admin.bounce-operator.test/admin/mail-settings')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('operatorMailbox', null));
});

it('shows operator users the index card with the mailbox state', function (): void {
    $admin = operatorBounceAdmin(operatorBounceOperator());

    $this->actingAs($admin)->get('http://admin.bounce-operator.test/admin/mail-settings')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('operatorMailbox.configured', false));

    messagingConfigureOperatorMailbox();

    $this->actingAs($admin)->get('http://admin.bounce-operator.test/admin/mail-settings')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('operatorMailbox.configured', true));
});

it('shows console values, where each comes from and the environment defaults — never a password', function (): void {
    $admin = operatorBounceAdmin(operatorBounceOperator());
    messagingConfigureOperatorMailbox();
    OperatorMailSetting::factory()->create(['bounce_imap_host' => 'imap.console.example', 'bounce_imap_password' => 'console-secret']);

    $response = $this->actingAs($admin)->get(operatorBounceUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/mail-settings/Operator')
            ->where('mailbox.imapHost', 'imap.console.example')
            ->where('mailbox.address', null)
            ->where('mailbox.sources.imapHost', 'database')
            ->where('mailbox.sources.address', 'environment')
            ->where('mailbox.defaults.address', 'bounces@mail.konventix.example')
            ->where('mailbox.hasDatabasePassword', true)
            ->where('mailbox.configured', true));

    $json = (string) json_encode($response->viewData('page'));
    expect($json)->not->toContain('console-secret')
        ->and($json)->not->toContain('environment-secret');
});

it('saves overrides, keeps blanks for the environment and audits field names only', function (): void {
    $admin = operatorBounceAdmin(operatorBounceOperator());

    $this->actingAs($admin)->put(operatorBounceUrl(), operatorBouncePayload([
        'address' => 'bounces@konventix.example',
        'imapHost' => 'imap.konventix.example',
        'imapUsername' => 'bounces',
        'imapPassword' => 'typed-secret',
    ]))->assertRedirect(operatorBounceUrl())->assertSessionHasNoErrors();

    $row = OperatorMailSetting::current();
    $audit = DB::table('audit_log_entries')->where('action', 'messaging.bounce-mailbox.saved')->sole();

    expect($row?->bounce_imap_host)->toBe('imap.konventix.example')
        ->and($row?->bounce_imap_folder)->toBeNull()
        ->and($row?->bounce_imap_password)->toBe('typed-secret')
        ->and(json_decode((string) $audit->context, true))->toMatchArray(['scope' => 'operator', 'password_changed' => true])
        ->and((string) $audit->context)->not->toContain('typed-secret');
});

it('refuses a host change that would reuse the stored console password', function (): void {
    $admin = operatorBounceAdmin(operatorBounceOperator());
    OperatorMailSetting::factory()->create(['bounce_imap_host' => 'imap.konventix.example', 'bounce_imap_username' => 'bounces', 'bounce_imap_password' => 'console-secret']);

    $this->actingAs($admin)->put(operatorBounceUrl(), operatorBouncePayload(['imapHost' => 'imap.attacker.example', 'imapUsername' => 'bounces']))
        ->assertSessionHasErrors(['imapPassword' => 'Enter the password again when you change the server or the username.']);

    expect(OperatorMailSetting::current()?->bounce_imap_host)->toBe('imap.konventix.example');
});

it('refuses a host change that would reuse the environment password', function (): void {
    $admin = operatorBounceAdmin(operatorBounceOperator());
    messagingConfigureOperatorMailbox();

    $this->actingAs($admin)->put(operatorBounceUrl(), operatorBouncePayload(['imapHost' => 'imap.attacker.example']))
        ->assertSessionHasErrors(['imapPassword']);
    $this->actingAs($admin)->postJson(operatorBounceUrl('/test'), operatorBouncePayload(['imapHost' => 'imap.attacker.example']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['imapPassword']);

    // Same server, other folder: the environment password still belongs here.
    $this->actingAs($admin)->put(operatorBounceUrl(), operatorBouncePayload(['imapFolder' => 'Bounces']))->assertSessionHasNoErrors();

    expect(OperatorMailSetting::current()?->bounce_imap_folder)->toBe('Bounces');
});

it('removes the console password so the environment applies again', function (): void {
    $admin = operatorBounceAdmin(operatorBounceOperator());
    messagingConfigureOperatorMailbox();
    OperatorMailSetting::factory()->create(['bounce_imap_password' => 'console-secret']);

    $this->actingAs($admin)->delete(operatorBounceUrl('/password'))->assertRedirect(operatorBounceUrl());

    expect(OperatorMailSetting::current()?->bounce_imap_password)->toBeNull()
        ->and(json_decode((string) DB::table('audit_log_entries')->where('action', 'messaging.bounce-mailbox.saved')->sole()->context, true)['password_changed'])->toBeTrue();
});

it('tests the mailbox the form describes, read-only, and throttles', function (): void {
    $admin = operatorBounceAdmin(operatorBounceOperator());
    messagingConfigureOperatorMailbox();
    $fake = messagingFakeInbox();

    $this->actingAs($admin)->postJson(operatorBounceUrl('/test'), operatorBouncePayload())
        ->assertOk()
        ->assertJson(['ok' => true]);

    expect($fake->opens)->toHaveCount(1)
        ->and($fake->opens[0]['readOnly'])->toBeTrue();

    foreach (range(2, 10) as $attempt) {
        $this->actingAs($admin)->postJson(operatorBounceUrl('/test'), operatorBouncePayload())->assertOk();
    }

    $this->actingAs($admin)->postJson(operatorBounceUrl('/test'), operatorBouncePayload())->assertStatus(429);
});

it('answers a brand user 403 on the save and the test, before validating', function (): void {
    $operator = operatorBounceOperator();
    $brand = Brand::factory()->for($operator)->create();
    $user = brandConsoleUser($brand, ['platform.access-admin', 'messaging.manage-sender-identity']);

    $this->actingAs($user)->delete(operatorBounceUrl('/password'))->assertForbidden();
    $this->actingAs($user)->postJson(operatorBounceUrl('/test'), ['imapPort' => 'x'])->assertForbidden();
});

it('refuses a non-ASCII bounce address', function (): void {
    $admin = operatorBounceAdmin(operatorBounceOperator());

    $this->actingAs($admin)->put(operatorBounceUrl(), operatorBouncePayload(['address' => 'bounces@münchen.example']))
        ->assertSessionHasErrors(['address']);
});

it('never pairs the environment password with a console host or username (R4)', function (string $column, string $value): void {
    $admin = operatorBounceAdmin(operatorBounceOperator());
    messagingConfigureOperatorMailbox();
    $fake = messagingFakeInbox();
    OperatorMailSetting::factory()->create([$column => $value, 'bounce_imap_password' => 'console-secret']);

    $this->actingAs($admin)->delete(operatorBounceUrl('/password'))->assertRedirect(operatorBounceUrl());

    expect(app(OperatorBounceMailboxSettings::class)->mailbox())->toBeNull()
        ->and(app(OperatorBounceMailboxSettings::class)->configured())->toBeFalse();

    $this->artisan('messaging:collect-bounces')->assertSuccessful();
    $this->actingAs($admin)->postJson(operatorBounceUrl('/test'), operatorBouncePayload())->assertOk()->assertJson(['ok' => false]);

    expect($fake->opens)->toBe([]);
})->with([
    'host' => ['bounce_imap_host', 'imap.attacker.example'],
    'username' => ['bounce_imap_username', 'someone-else'],
]);

it('still uses the environment password when nothing or only the case of the host is overridden', function (): void {
    messagingConfigureOperatorMailbox();
    expect(app(OperatorBounceMailboxSettings::class)->mailbox())->not->toBeNull();

    OperatorMailSetting::factory()->create(['bounce_imap_host' => ' IMAP.Konventix.Example ']);
    app(OperatorBounceMailboxSettings::class)->forget();

    expect(app(OperatorBounceMailboxSettings::class)->mailbox())->not->toBeNull();
});
