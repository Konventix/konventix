<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Timebox;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\ConsoleSso\ConsoleOidcSettings;
use Konventix\Identity\Models\ConsoleOidcSetting;
use Konventix\Identity\Models\Passkey;
use Konventix\Identity\Models\User;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Actions\VerifyPasskey;

/**
 * #534 spec §6.2 and §9 "SSO only": with console sign-in on and SSO only
 * set, the console host keeps password, passkey, reset and social sign-in
 * for the break-glass list alone; brand hosts are untouched; the CLI clears
 * the console switches. Host `admin.ssoonly.test`; `ssoOnly*` names are
 * scoped to this file.
 */
const SSO_ONLY_BASE = 'http://admin.ssoonly.test';

const SSO_ONLY_NEW_PASSWORD = 'Correct-Horse-9-Battery';

beforeEach(function (): void {
    identityOidcOperator('admin.ssoonly.test');

    $this->idp = new IdentityFakeOidcProvider;
    // Spelled the way an operator might type it into Helm (Review Focus 1).
    $this->idp->configure(['enforce' => true, 'break_glass_emails' => ' Rescue@Example.test ']);
    $this->idp->fake();

    $this->staff = User::factory()->create(['email' => 'staff@ssoonly.test']);
    $this->rescue = User::factory()->create(['email' => 'rescue@example.test']);
});

/**
 * The passkey ceremony on the console host with the package's verification
 * stubbed (PasskeyTest's pattern). `mock()` is protected on the TestCase, so
 * the test closure stubs `VerifyPasskey` and hands the raw id in (tests.md).
 */
function ssoOnlyPasskeyPost(object $test, string $rawId): TestResponse
{
    $test->getJson(SSO_ONLY_BASE.'/passkeys/login/options')->assertOk();

    return $test->from(SSO_ONLY_BASE.'/login')
        ->post(SSO_ONLY_BASE.'/passkeys/login', ['credential' => passkeyAssertion($rawId, 'admin.ssoonly.test')]);
}

it('refuses password sign-in on the console for everyone but the break-glass list', function (): void {
    $this->from(SSO_ONLY_BASE.'/login')
        ->post(SSO_ONLY_BASE.'/login', ['email' => 'staff@ssoonly.test', 'password' => 'password'])
        ->assertSessionHasErrors(['email' => __('Password and passkey sign-in are switched off for this console. Sign in with single sign-on.')]);

    $this->assertGuest();
});

it('lets a break-glass address in with its password', function (): void {
    $this->post(SSO_ONLY_BASE.'/login', ['email' => 'rescue@example.test', 'password' => 'password'])
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($this->rescue);
});

it('leaves brand hosts alone', function (): void {
    $this->withBrand();

    $this->post(route('login.store'), ['email' => 'staff@ssoonly.test', 'password' => 'password'])
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($this->staff);
});

it('leaves the brand host reset-link request alone', function (): void {
    Queue::fake();
    $this->withBrand();

    $this->post(route('password.email'), ['email' => 'staff@ssoonly.test'])->assertSessionHas('status');

    expect(DB::table('password_reset_tokens')->where('email', 'staff@ssoonly.test')->exists())->toBeTrue();
});

it('does nothing while console sign-in itself is off', function (): void {
    $this->idp->configure(['enabled' => false, 'enforce' => true]);

    $this->post(SSO_ONLY_BASE.'/login', ['email' => 'staff@ssoonly.test', 'password' => 'password'])
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($this->staff);
});

it('leaves password sign-in open while the client secret is missing', function (): void {
    $this->idp->configure(['enforce' => true, 'client_secret' => '']);

    $this->post(SSO_ONLY_BASE.'/login', ['email' => 'staff@ssoonly.test', 'password' => 'password'])
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($this->staff);
});

it('keeps the password form closed when the provider cannot be reached', function (): void {
    $this->idp->down = true;

    $this->get(SSO_ONLY_BASE.'/login')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('consoleSso.ssoOnly', true)
            ->where('consoleSso.available', false));

    $this->post(SSO_ONLY_BASE.'/login', ['email' => 'staff@ssoonly.test', 'password' => 'password'])
        ->assertSessionHasErrors('email');

    $this->assertGuest();

    $this->post(SSO_ONLY_BASE.'/login', ['email' => 'rescue@example.test', 'password' => 'password'])
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($this->rescue);
});

it('refuses a passkey on the console for an account off the break-glass list', function (): void {
    $this->skipUnlessFortifyHas(Features::passkeys());
    $rawId = random_bytes(32);
    $passkey = Passkey::factory()->for($this->staff)->withCredentialId($rawId)->create();
    $this->mock(VerifyPasskey::class, function ($mock) use ($passkey): void {
        $mock->shouldReceive('__invoke')->once()->andReturn($passkey);
    });

    ssoOnlyPasskeyPost($this, $rawId)->assertSessionHasErrors('credential');

    $this->assertGuest();
});

it('lets a break-glass account in with its passkey', function (): void {
    $this->skipUnlessFortifyHas(Features::passkeys());
    $rawId = random_bytes(32);
    $passkey = Passkey::factory()->for($this->rescue)->withCredentialId($rawId)->create();
    $this->mock(VerifyPasskey::class, function ($mock) use ($passkey): void {
        $mock->shouldReceive('__invoke')->once()->andReturn($passkey);
    });

    ssoOnlyPasskeyPost($this, $rawId)->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($this->rescue);
});

it('answers a reset-link request off the list without creating a token', function (): void {
    Queue::fake();

    $this->from(SSO_ONLY_BASE.'/forgot-password')
        ->post(SSO_ONLY_BASE.'/forgot-password', ['email' => 'staff@ssoonly.test'])
        ->assertSessionHas('status');

    expect(DB::table('password_reset_tokens')->where('email', 'staff@ssoonly.test')->exists())->toBeFalse();

    $this->from(SSO_ONLY_BASE.'/forgot-password')
        ->post(SSO_ONLY_BASE.'/forgot-password', ['email' => 'rescue@example.test'])
        ->assertSessionHas('status');

    expect(DB::table('password_reset_tokens')->where('email', 'rescue@example.test')->exists())->toBeTrue();
});

it('answers the refused reset-link request inside the broker\'s timebox', function (): void {
    Queue::fake();
    config(['auth.timebox_duration' => 123456]);

    $spy = new class extends Timebox
    {
        /** @var list<int> */
        public array $durations = [];

        public function call(callable $callback, int $microseconds)
        {
            $this->durations[] = $microseconds;

            return $callback($this);
        }
    };
    app()->instance(Timebox::class, $spy);

    $this->post(SSO_ONLY_BASE.'/forgot-password', ['email' => 'staff@ssoonly.test'])->assertSessionHas('status');

    expect($spy->durations)->toBe([123456]);
});

it('refuses a password reset on the console except for the break-glass list', function (): void {
    $staffToken = Password::broker()->createToken($this->staff);

    $this->from(SSO_ONLY_BASE.'/login')
        ->post(SSO_ONLY_BASE.'/reset-password', [
            'token' => $staffToken,
            'email' => 'staff@ssoonly.test',
            'password' => SSO_ONLY_NEW_PASSWORD,
            'password_confirmation' => SSO_ONLY_NEW_PASSWORD,
        ])
        ->assertSessionHasErrors('email');

    expect(Hash::check(SSO_ONLY_NEW_PASSWORD, (string) $this->staff->fresh()?->password))->toBeFalse();

    $rescueToken = Password::broker()->createToken($this->rescue);

    $this->post(SSO_ONLY_BASE.'/reset-password', [
        'token' => $rescueToken,
        'email' => 'rescue@example.test',
        'password' => SSO_ONLY_NEW_PASSWORD,
        'password_confirmation' => SSO_ONLY_NEW_PASSWORD,
    ])->assertSessionHasNoErrors();

    expect(Hash::check(SSO_ONLY_NEW_PASSWORD, (string) $this->rescue->fresh()?->password))->toBeTrue();
});

it('refuses Steam sign-in on the console host', function (): void {
    $this->get(SSO_ONLY_BASE.'/auth/steam/redirect')
        ->assertRedirect()
        ->assertSessionHasErrors('sso');
});

it('clears the console switches from the command line and audits it', function (): void {
    ConsoleOidcSetting::factory()->create(['enabled' => true, 'enforce' => true, 'issuer' => 'https://kept.example.test/']);

    $this->artisan('identity:console-sso:disable')->assertSuccessful();

    $row = ConsoleOidcSetting::query()->sole();
    expect($row->enabled)->toBeNull()
        ->and($row->enforce)->toBeNull()
        ->and($row->issuer)->toBe('https://kept.example.test/');

    $entry = AuditLogEntry::query()->where('action', 'identity.console-sso.switches-reset')->sole();
    expect($entry->actor_type)->toBe('system')
        ->and($entry->actor_id)->toBe('identity:console-sso-cli')
        ->and($entry->context)->toMatchArray(['enabled_was' => true, 'enforce_was' => true]);
});

it('says so when the configuration itself keeps SSO only on', function (): void {
    $this->artisan('identity:console-sso:disable')
        ->expectsOutputToContain('consoleOidc.enforce')
        ->assertSuccessful();
});

it('reads the break-glass list case-insensitively and by whole address', function (): void {
    $settings = app(ConsoleOidcSettings::class);

    expect($settings->isBreakGlass('RESCUE@Example.test'))->toBeTrue()
        ->and($settings->isBreakGlass('rescue@example.test.evil'))->toBeFalse()
        ->and($settings->isBreakGlass('xrescue@example.test'))->toBeFalse()
        ->and($settings->isBreakGlass(null))->toBeFalse();

    $this->post(SSO_ONLY_BASE.'/login', ['email' => 'RESCUE@Example.test', 'password' => 'password'])
        ->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($this->rescue);
});

it('refuses the social callback on the console host but not on a brand host', function (): void {
    $this->get(SSO_ONLY_BASE.'/auth/steam/callback')
        ->assertRedirect()
        ->assertSessionHasErrors('sso');

    $this->app->forgetScopedInstances();
    $this->withBrand();

    $this->get('http://localhost/auth/steam/callback')->assertSessionDoesntHaveErrors('sso');
});

it('does not log anybody in at the two-factor challenge on the console host without a started login', function (): void {
    $this->post(SSO_ONLY_BASE.'/two-factor-challenge', ['code' => '000000']);

    $this->assertGuest();
});
