<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\ConnectSettlementAccount;
use Konventix\Commerce\Events\SettlementAccountConnected;
use Konventix\Commerce\Exceptions\BrandAlreadyHasLiveProviderException;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Models\StripeSettings;
use Konventix\Commerce\Settlement\OfferedSettlementAccounts;
use Konventix\Commerce\Settlement\Stripe\StripeApi;
use Konventix\Commerce\Settlement\Stripe\StripeCheckoutSession;
use Konventix\Commerce\Settlement\Stripe\StripeCredentials;
use Konventix\Commerce\Settlement\Stripe\StripeWebhookEvents;
use Konventix\Commerce\Settlement\Unzer\UnzerApi;
use Konventix\Commerce\Settlement\Unzer\UnzerPaymentSnapshot;
use Konventix\Commerce\Settlement\Unzer\UnzerPaypageSnapshot;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleSelection;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0029/ADR-0039: the settlement-account console — connecting where a
 * brand's money goes. The Unzer SDK call is faked at its seam; Stripe is
 * faked only to prove it is never called at all, because enabling Stripe
 * for a brand is a local flag since ADR-0058 — no account is created, no
 * onboarding is started, nothing leaves the process.
 */
final class SettlementAdminTestFakeStripe implements StripeApi
{
    /** @var list<string> */
    public array $calls = [];

    public function createCheckoutSession(array $params): StripeCheckoutSession
    {
        $this->calls[] = 'createCheckoutSession';

        return new StripeCheckoutSession(id: 'cs_x', url: 'https://stripe.test/x');
    }

    /**
     * Nothing took this payment's money back (#235). Every fake here answers
     * the empty pair unless its own test says otherwise.
     *
     * @return array{disputes: list<array{id: string, status: string, amount: int, currency: string, reason: ?string, fee: ?int, created: ?int}>, refunds: list<array{id: string, amount: int, currency: string, reason: ?string, charge: ?string, created: ?int}>}
     */
    public function fetchPaymentIntentReversals(string $paymentIntentId): array
    {
        return ['disputes' => [], 'refunds' => []];
    }

    public function createRefund(array $params): string
    {
        $this->calls[] = 'createRefund';

        return 're_test_fake';
    }

    /**
     * @return array{status: string, payment_status: string, payment_intent: ?string, payment_intent_status: ?string}
     */
    public function fetchCheckoutSession(string $sessionId): array
    {
        $this->calls[] = 'fetchCheckoutSession';

        return [
            'status' => 'open',
            'payment_status' => 'unpaid',
            'payment_intent' => null,
            'payment_intent_status' => null,
        ];
    }

    public function expireCheckoutSession(string $sessionId): void {}
}

final class SettlementAdminTestFakeUnzer implements UnzerApi
{
    /** @var list<array{url: string, privateKey: string}> */
    public array $webhooks = [];

    public function createPaypage(float $amount, string $currency, string $orderId, string $returnUrl, string $privateKey): UnzerPaypageSnapshot
    {
        return new UnzerPaypageSnapshot(id: 'ppg_x', redirectUrl: 'https://unzer.test/x');
    }

    public function fetchPayment(string $paymentId, string $privateKey): UnzerPaymentSnapshot
    {
        return new UnzerPaymentSnapshot(id: $paymentId, state: 'pending', orderId: null);
    }

    public function fetchPaymentByOrderId(string $orderId, string $privateKey): ?UnzerPaymentSnapshot
    {
        return null;
    }

    public function refundPayment(string $paymentId, float $amount, string $privateKey): string
    {
        return 'chg_test_fake';
    }

    public function registerWebhook(string $url, string $privateKey): void
    {
        $this->webhooks[] = ['url' => $url, 'privateKey' => $privateKey];
    }
}

/**
 * @return array{0: User, 1: Brand}
 */
function settlementAdminOperator(array $permissions = ['platform.access-admin', 'commerce.manage-settlement-account', 'commerce.manage-brand-settings']): array
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.settlement.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Operator Admin',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    $brand = test()->withBrand(Brand::factory()->for($operator)->create());

    return [$admin, $brand];
}

it('403s an admin without the manage capability', function (): void {
    [$admin] = settlementAdminOperator(['platform.access-admin']);

    $this->actingAs($admin)
        ->get('http://admin.settlement.test/admin/settlement-accounts')
        ->assertForbidden();
});

it('lists a brand\'s live accounts with offered flags and remaining connectable providers', function (): void {
    [$admin, $brand] = settlementAdminOperator();

    SettlementAccount::factory()->create([
        'brand_id' => $brand->id,
        'provider' => SettlementAccount::PROVIDER_MOLLIE,
        'credentials' => ['api_key' => 'k'],
    ]);
    SettlementAccount::factory()->create([
        'brand_id' => $brand->id,
        'provider' => SettlementAccount::PROVIDER_UNZER,
        'credentials' => ['private_key' => 'p'],
    ]);

    $this->actingAs($admin)
        ->get('http://admin.settlement.test/admin/settlement-accounts')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/settlement-accounts/Index')
            ->has('brands', 1)
            ->has('brands.0.accounts', 2)
            ->where('brands.0.accounts.0.provider', 'mollie')
            ->where('brands.0.accounts.0.offered', true)
            ->where('brands.0.accounts.1.provider', 'unzer')
            ->where('brands.0.connectableProviders', ['stripe', 'bank_transfer', 'on_site']));
});

it('still offers the remaining providers once one is connected', function (): void {
    [$admin, $brand] = settlementAdminOperator();

    SettlementAccount::factory()->create([
        'brand_id' => $brand->id,
        'provider' => SettlementAccount::PROVIDER_MOLLIE,
        'credentials' => ['api_key' => 'k'],
    ]);

    $this->actingAs($admin)
        ->get('http://admin.settlement.test/admin/settlement-accounts')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('brands.0.connectableProviders', ['stripe', 'unzer', 'bank_transfer', 'on_site']));
});

/*
 * The instance's own Stripe account card (ADR-0058 point 2, #215).
 * Everything an operator needs is a page prop, because they meet the
 * console before they meet the docs: the endpoint URL for *this* instance,
 * the seven events it must be subscribed to, which key is installed and
 * where it came from — never a key's value.
 */
it('tells the operator the webhook endpoint and the events it must listen to', function (): void {
    [$admin] = settlementAdminOperator();

    config()->set('services.stripe.secret', 'sk_test_abcd');
    config()->set('services.stripe.webhook_secret', 'whsec_x');

    $this->actingAs($admin)
        ->get('http://admin.settlement.test/admin/settlement-accounts')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            // The endpoint is host-agnostic (`routes/api/` carries no domain),
            // so `route()` answers with whichever host the console renders on —
            // here the operator admin host, which is a host of the instance
            // exactly like a brand host is.
            ->where('stripeSetup.webhookUrl', 'http://admin.settlement.test/api/commerce/webhooks/stripe')
            ->where('stripeSetup.events', StripeWebhookEvents::ALL)
            ->has('stripeSetup.events', 7)
            ->where('stripeSetup.configured', true)
            ->where('stripeSetup.webhookSecretSet', true)
            ->where('stripeSetup.source', 'environment')
            ->where('stripeSetup.mode', 'test')
            ->where('stripeSetup.lastFour', 'abcd')
            ->where('stripeSetup.secretGroupHint', fn (string $hint): bool => str_contains($hint, 'STRIPE_SECRET')
                && str_contains($hint, 'STRIPE_WEBHOOK_SECRET')
                && str_contains($hint, 'secrets.payments')));
});

it('reports the credentials as missing when either one is blank', function (string $secret, string $webhookSecret, bool $configured, bool $secretSet, bool $webhookSet): void {
    [$admin] = settlementAdminOperator();

    config()->set('services.stripe.secret', $secret);
    config()->set('services.stripe.webhook_secret', $webhookSecret);

    $this->actingAs($admin)
        ->get('http://admin.settlement.test/admin/settlement-accounts')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            // `configured` is the pair — half of it cannot charge anything
            // (ADR-0039 point 2) — while the two halves report themselves.
            ->where('stripeSetup.configured', $configured)
            ->where('stripeSetup.secretKeySet', $secretSet)
            ->where('stripeSetup.webhookSecretSet', $webhookSet)
            // Never the values themselves — the prop says whether, not what.
            ->where('stripeSetup.webhookUrl', 'http://admin.settlement.test/api/commerce/webhooks/stripe'));
})->with([
    'neither set' => ['', '', false, false, false],
    'no secret key' => ['', 'whsec_x', false, false, true],
    'no signing secret' => ['sk_test_x', '', false, true, false],
    'both set' => ['sk_test_x', 'whsec_x', true, true, true],
]);

it('saves this instance\'s Stripe keys from the console, encrypted, and prefers them over the environment', function (): void {
    [$admin] = settlementAdminOperator();

    config()->set('services.stripe.secret', 'sk_test_environment_9999');
    config()->set('services.stripe.webhook_secret', 'whsec_environment');

    $this->actingAs($admin)
        ->put('http://admin.settlement.test/admin/settlement-accounts/stripe/settings', [
            'secretKey' => 'sk_test_console_1234',
            'webhookSecret' => 'whsec_console',
            'publishableKey' => 'pk_test_console',
        ])
        ->assertRedirect('http://admin.settlement.test/admin/settlement-accounts');

    $settings = StripeSettings::query()->sole();

    expect($settings->secret_key)->toBe('sk_test_console_1234')
        ->and($settings->webhook_secret)->toBe('whsec_console')
        ->and(app(StripeCredentials::class)->secret())->toBe('sk_test_console_1234');

    // The console reads back which key is installed, never the key.
    $this->actingAs($admin)
        ->get('http://admin.settlement.test/admin/settlement-accounts')
        ->assertOk()
        ->assertDontSee('sk_test_console_1234')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('stripeSetup.source', 'database')
            ->where('stripeSetup.mode', 'test')
            ->where('stripeSetup.lastFour', '1234')
            ->where('stripeSetup.publishableKeySet', true));
});

it('refuses keys that are not the Stripe shapes they claim to be', function (array $payload, string $field): void {
    [$admin] = settlementAdminOperator();

    $this->actingAs($admin)
        ->put('http://admin.settlement.test/admin/settlement-accounts/stripe/settings', $payload)
        ->assertSessionHasErrors($field);

    expect(StripeSettings::query()->count())->toBe(0);
})->with([
    'a publishable key in the secret field' => [
        ['secretKey' => 'pk_test_nope', 'webhookSecret' => 'whsec_x', 'publishableKey' => null],
        'secretKey',
    ],
    'an endpoint id instead of its signing secret' => [
        ['secretKey' => 'sk_test_x', 'webhookSecret' => 'we_1234', 'publishableKey' => null],
        'webhookSecret',
    ],
    'a secret key in the publishable field' => [
        ['secretKey' => 'sk_test_x', 'webhookSecret' => 'whsec_x', 'publishableKey' => 'sk_test_x'],
        'publishableKey',
    ],
]);

it('never flashes a Stripe key back into the session when the form is rejected', function (): void {
    // A rejected form flashes the whole request body into `_old_input` so the
    // page can repopulate — and `config/session.php` leaves `SESSION_ENCRYPT`
    // off, so a good `sk_live_` beside a mistyped signing secret would sit in
    // the session store as cleartext. `dontFlash` in `bootstrap/app.php` is
    // the only thing between the two.
    [$admin] = settlementAdminOperator();

    $this->actingAs($admin)
        ->put('http://admin.settlement.test/admin/settlement-accounts/stripe/settings', [
            'secretKey' => 'sk_live_never_flash_me_9999',
            'webhookSecret' => 'we_not_a_signing_secret',
            'publishableKey' => 'pk_live_never_flash_me_9999',
        ])
        ->assertSessionHasErrors('webhookSecret');

    $session = json_encode(session()->all());

    expect($session)->not->toContain('sk_live_never_flash_me_9999')
        ->and($session)->not->toContain('pk_live_never_flash_me_9999')
        ->and(session()->getOldInput('secretKey'))->toBeNull()
        ->and(session()->getOldInput('publishableKey'))->toBeNull();
});

it('never flashes a brand PSP key back into the session either', function (string $provider, string $field, string $value): void {
    // Mollie's and Unzer's keys predate this branch and ride the same
    // channel; one `dontFlash` list covers all four credentials.
    [$admin] = settlementAdminOperator();

    $this->actingAs($admin)
        ->post('http://admin.settlement.test/admin/settlement-accounts/'.$provider, [
            'brand_id' => 'not-a-ulid',
            $field => $value,
        ])
        ->assertSessionHasErrors('brand_id');

    expect(json_encode(session()->all()))->not->toContain($value)
        ->and(session()->getOldInput($field))->toBeNull();
})->with([
    'mollie' => ['mollie', 'api_key', 'live_mollie_never_flash_me'],
    'unzer' => ['unzer', 'private_key', 's-priv-never-flash-me'],
]);

it('clears the console keys so the environment applies again', function (): void {
    [$admin] = settlementAdminOperator();

    config()->set('services.stripe.secret', 'sk_test_environment_9999');
    config()->set('services.stripe.webhook_secret', 'whsec_environment');

    $this->actingAs($admin)
        ->put('http://admin.settlement.test/admin/settlement-accounts/stripe/settings', [
            'secretKey' => 'sk_test_console_1234',
            'webhookSecret' => 'whsec_console',
            'publishableKey' => null,
        ])
        ->assertRedirect();

    $this->actingAs($admin)
        ->delete('http://admin.settlement.test/admin/settlement-accounts/stripe/settings')
        ->assertRedirect('http://admin.settlement.test/admin/settlement-accounts');

    expect(StripeSettings::query()->count())->toBe(0)
        ->and(app(StripeCredentials::class)->secret())->toBe('sk_test_environment_9999')
        ->and(app(StripeCredentials::class)->source())->toBe('environment');
});

it('403s an admin without the manage capability on the Stripe keys', function (): void {
    [$admin] = settlementAdminOperator(['platform.access-admin']);

    $this->actingAs($admin)
        ->put('http://admin.settlement.test/admin/settlement-accounts/stripe/settings', [
            'secretKey' => 'sk_test_console_1234',
            'webhookSecret' => 'whsec_console',
            'publishableKey' => null,
        ])
        ->assertForbidden();

    $this->actingAs($admin)
        ->delete('http://admin.settlement.test/admin/settlement-accounts/stripe/settings')
        ->assertForbidden();

    expect(StripeSettings::query()->count())->toBe(0);
});

it('saves a custom checkout label', function (): void {
    [$admin, $brand] = settlementAdminOperator();

    $account = SettlementAccount::factory()->create([
        'brand_id' => $brand->id,
        'provider' => SettlementAccount::PROVIDER_MOLLIE,
        'credentials' => ['api_key' => 'k'],
    ]);

    $this->actingAs($admin)
        ->put('http://admin.settlement.test/admin/settlement-accounts/'.$account->id.'/label', [
            'checkoutLabel' => 'Pay by card',
        ])
        ->assertRedirect();

    expect($account->refresh()->checkout_label)->toBe('Pay by card');
});

it('corrects a Stripe statement descriptor suffix in place', function (): void {
    // A typo in what the payer reads on their card statement used to cost a
    // disconnect and a re-enable, because `connectStripe()` refuses a second
    // live Stripe row — while the checkout label beside it edited in place.
    [$admin, $brand] = settlementAdminOperator();

    $account = SettlementAccount::factory()->create([
        'brand_id' => $brand->id,
        'provider' => SettlementAccount::PROVIDER_STRIPE,
        'statement_descriptor_suffix' => 'SXLNA',
    ]);

    $this->actingAs($admin)
        ->put('http://admin.settlement.test/admin/settlement-accounts/'.$account->id.'/label', [
            'checkoutLabel' => 'Pay by card',
            'statementDescriptorSuffix' => 'SXLAN',
        ])
        ->assertRedirect();

    expect($account->refresh()->statement_descriptor_suffix)->toBe('SXLAN')
        ->and($account->checkout_label)->toBe('Pay by card');

    // And clearing it is a legitimate choice: no suffix means Stripe uses the
    // account's own descriptor, which is what a brand-less row had before.
    $this->actingAs($admin)
        ->put('http://admin.settlement.test/admin/settlement-accounts/'.$account->id.'/label', [
            'checkoutLabel' => 'Pay by card',
            'statementDescriptorSuffix' => null,
        ])
        ->assertRedirect();

    expect($account->refresh()->statement_descriptor_suffix)->toBeNull();
});

it('leaves the statement descriptor alone when the form does not send it', function (): void {
    // The checkout label and the descriptor are edited by the same form, but
    // an omitted key is not a cleared value: a caller that only knows about
    // the label — an older client, a partial update — must not silently wipe
    // what the payer reads on their card statement. Explicit null clears; a
    // missing key changes nothing.
    [$admin, $brand] = settlementAdminOperator();

    $account = SettlementAccount::factory()->create([
        'brand_id' => $brand->id,
        'provider' => SettlementAccount::PROVIDER_STRIPE,
        'statement_descriptor_suffix' => 'SXLAN',
    ]);

    $this->actingAs($admin)
        ->put('http://admin.settlement.test/admin/settlement-accounts/'.$account->id.'/label', [
            'checkoutLabel' => 'Pay by card',
        ])
        ->assertRedirect();

    expect($account->refresh()->statement_descriptor_suffix)->toBe('SXLAN')
        ->and($account->checkout_label)->toBe('Pay by card');
});

it('holds an edited statement descriptor suffix to the same budget the enable form uses', function (): void {
    [$admin, $brand] = settlementAdminOperator();

    $account = SettlementAccount::factory()->create([
        'brand_id' => $brand->id,
        'provider' => SettlementAccount::PROVIDER_STRIPE,
        'statement_descriptor_suffix' => 'SXLAN',
    ]);

    $this->actingAs($admin)
        ->put('http://admin.settlement.test/admin/settlement-accounts/'.$account->id.'/label', [
            'checkoutLabel' => 'Pay by card',
            'statementDescriptorSuffix' => 'SXLAN EVENT',
        ])
        ->assertSessionHasErrors('statementDescriptorSuffix');

    expect($account->refresh()->statement_descriptor_suffix)->toBe('SXLAN');
});

it('leaves a non-Stripe account\'s statement descriptor alone', function (): void {
    // The column exists on every row; only Stripe reads it. A hand-made POST
    // must not park a dead value on a Mollie account.
    [$admin, $brand] = settlementAdminOperator();

    $account = SettlementAccount::factory()->create([
        'brand_id' => $brand->id,
        'provider' => SettlementAccount::PROVIDER_MOLLIE,
        'credentials' => ['api_key' => 'k'],
    ]);

    $this->actingAs($admin)
        ->put('http://admin.settlement.test/admin/settlement-accounts/'.$account->id.'/label', [
            'checkoutLabel' => 'Pay by card',
            'statementDescriptorSuffix' => 'SXLAN',
        ])
        ->assertRedirect();

    expect($account->refresh()->statement_descriptor_suffix)->toBeNull()
        ->and($account->checkout_label)->toBe('Pay by card');
});

it('connects Mollie in one step and emits the contract event', function (): void {
    [$admin, $brand] = settlementAdminOperator();

    Event::fake([SettlementAccountConnected::class]);

    $this->actingAs($admin)
        ->post('http://admin.settlement.test/admin/settlement-accounts/mollie', [
            'brand_id' => $brand->id,
            'api_key' => 'live_key_1234567890',
        ])
        ->assertRedirect();

    $account = SettlementAccount::withoutBrandScope()->where('brand_id', $brand->id)->sole();

    expect($account->provider)->toBe('mollie')
        ->and($account->credentials)->toBe(['api_key' => 'live_key_1234567890'])
        ->and($account->connected_at)->not->toBeNull();

    Event::assertDispatched(
        SettlementAccountConnected::class,
        fn (SettlementAccountConnected $e): bool => $e->brandId === $brand->id && $e->provider === 'mollie',
    );
});

it('connects Unzer and registers this deployment as the account webhook', function (): void {
    [$admin, $brand] = settlementAdminOperator();

    $unzer = new SettlementAdminTestFakeUnzer;
    app()->instance(UnzerApi::class, $unzer);

    $this->actingAs($admin)
        ->post('http://admin.settlement.test/admin/settlement-accounts/unzer', [
            'brand_id' => $brand->id,
            'private_key' => 's-priv-1234567890',
        ])
        ->assertRedirect();

    $account = SettlementAccount::withoutBrandScope()->where('brand_id', $brand->id)->sole();

    // Without this registration no Unzer payment would ever settle.
    expect($unzer->webhooks)->toHaveCount(1)
        ->and($unzer->webhooks[0]['url'])->toContain('/api/commerce/webhooks/unzer/'.$account->id)
        ->and($unzer->webhooks[0]['privateKey'])->toBe('s-priv-1234567890');
});

it('enables Stripe for a brand without calling Stripe at all', function (): void {
    // ADR-0058 point 3: a Stripe row means "this brand sells through this
    // instance's Stripe account", nothing more — an ordinary POST with a
    // redirect back, no account creation, no hosted onboarding, no
    // external redirect.
    [$admin, $brand] = settlementAdminOperator();

    $stripe = new SettlementAdminTestFakeStripe;
    app()->instance(StripeApi::class, $stripe);

    Event::fake([SettlementAccountConnected::class]);

    $this->actingAs($admin)
        ->post('http://admin.settlement.test/admin/settlement-accounts/stripe', [
            'brand_id' => $brand->id,
            'checkout_label' => 'Karte, Apple Pay',
            'statement_descriptor_suffix' => 'SXLAN',
        ])
        ->assertRedirect('http://admin.settlement.test/admin/settlement-accounts');

    $account = SettlementAccount::withoutBrandScope()->where('brand_id', $brand->id)->sole();

    expect($stripe->calls)->toBe([])
        ->and($account->provider)->toBe('stripe')
        ->and($account->provider_account_id)->toBeNull()
        ->and($account->capabilities)->toBeNull()
        ->and($account->checkout_label)->toBe('Karte, Apple Pay')
        ->and($account->statement_descriptor_suffix)->toBe('SXLAN')
        ->and($account->connected_at)->not->toBeNull();

    Event::assertDispatched(
        SettlementAccountConnected::class,
        fn (SettlementAccountConnected $e): bool => $e->brandId === $brand->id && $e->provider === 'stripe',
    );
});

it('announces enabling Stripe on the channel the layout actually renders', function (): void {
    // `flash.toast` is what `flashToast.ts` listens to and what
    // `HandleInertiaRequests` shares; a plain `->with('success', …)` reaches
    // nothing, and the operator sees no confirmation at all.
    [$admin, $brand] = settlementAdminOperator();
    app()->instance(StripeApi::class, new SettlementAdminTestFakeStripe);

    $this->actingAs($admin)
        ->post('http://admin.settlement.test/admin/settlement-accounts/stripe', ['brand_id' => $brand->id])
        ->assertRedirect();

    expect(session('inertia.flash_data'))->toHaveKey('toast')
        ->and(session('inertia.flash_data')['toast']['type'])->toBe('success');
});

it('records who set and who cleared this instance\'s Stripe keys, and never what they were', function (): void {
    // A live-key rotation is exactly the privileged action with no domain
    // event that `AuditRecorder` exists for (Round 6, D-BATCH) — a stronger
    // candidate for the trail than the CSV export that uses it today.
    [$admin] = settlementAdminOperator();

    $this->actingAs($admin)
        ->put('http://admin.settlement.test/admin/settlement-accounts/stripe/settings', [
            'secretKey' => 'sk_live_audited_wxyz',
            'webhookSecret' => 'whsec_audited',
            'publishableKey' => null,
        ])
        ->assertRedirect();

    $saved = AuditLogEntry::query()->where('action', 'commerce.stripe-settings.saved')->sole();

    expect($saved->actor_user_id)->toBe((string) $admin->getKey())
        ->and(json_encode($saved->context))->not->toContain('sk_live_audited_wxyz')
        ->and(json_encode($saved->context))->not->toContain('whsec_audited')
        // What is worth knowing without knowing the key: which key is now
        // installed, and whether it moves real money.
        ->and($saved->context['mode'])->toBe('live')
        ->and($saved->context['last_four'])->toBe('wxyz');

    $this->actingAs($admin)
        ->delete('http://admin.settlement.test/admin/settlement-accounts/stripe/settings')
        ->assertRedirect();

    expect(AuditLogEntry::query()->where('action', 'commerce.stripe-settings.cleared')->sole()->actor_user_id)
        ->toBe((string) $admin->getKey());
});

it('refuses a statement descriptor suffix Stripe would reject', function (string $suffix): void {
    // Stripe caps the whole statement descriptor at 22 characters, account
    // prefix included, and refuses the characters below — checked at save
    // time rather than discovered as a rejected Checkout Session. The prefix
    // is unreadable from here (ADR-0058 removed `fetchAccount()` with
    // Connect), so the budget is the worst legal case: a 10-character prefix
    // plus its separator leaves 11, and the rule keeps 10.
    [$admin, $brand] = settlementAdminOperator();

    $this->actingAs($admin)
        ->post('http://admin.settlement.test/admin/settlement-accounts/stripe', [
            'brand_id' => $brand->id,
            'statement_descriptor_suffix' => $suffix,
        ])
        ->assertSessionHasErrors('statement_descriptor_suffix');

    expect(SettlementAccount::withoutBrandScope()->where('brand_id', $brand->id)->count())->toBe(0);
})->with([
    'longer than 22 characters' => ['SXLAN LAN PARTY EVENTS!'],
    'longer than the account prefix leaves room for' => ['SXLAN EVENT'],
    'characters Stripe forbids' => ['SX<LAN>'],
    'no latin character at all' => ['1234'],
]);

it('accepts a suffix that fits beside the longest prefix Stripe allows', function (): void {
    // Ten characters is the budget, not an arbitrary shortening: it is what
    // survives a 10-character account prefix and its separator inside
    // Stripe's 22-character cap (ADR-0058 point 3).
    [$admin, $brand] = settlementAdminOperator();
    app()->instance(StripeApi::class, new SettlementAdminTestFakeStripe);

    $this->actingAs($admin)
        ->post('http://admin.settlement.test/admin/settlement-accounts/stripe', [
            'brand_id' => $brand->id,
            'statement_descriptor_suffix' => 'SXLAN EVNT',
        ])
        ->assertSessionHasNoErrors();

    expect(SettlementAccount::withoutBrandScope()->where('brand_id', $brand->id)->sole()->statement_descriptor_suffix)
        ->toBe('SXLAN EVNT');
});

it('enables Stripe with no key configured, but does not offer it at checkout', function (): void {
    // ADR-0058 point 3: `isOffered()` for Stripe is "live, and this instance
    // can charge" — the enablement flag says nothing about whether it can.
    // Charging takes the pair: a key with no signing secret would take money
    // through a webhook nothing can verify (ADR-0039 point 2).
    [$admin, $brand] = settlementAdminOperator();

    config()->set('services.stripe.secret', '');
    config()->set('services.stripe.webhook_secret', '');

    $this->actingAs($admin)
        ->post('http://admin.settlement.test/admin/settlement-accounts/stripe', ['brand_id' => $brand->id])
        ->assertRedirect();

    $account = SettlementAccount::withoutBrandScope()->where('brand_id', $brand->id)->sole();

    expect($account->isOffered())->toBeFalse();

    // The key alone is still not enough.
    config()->set('services.stripe.secret', 'sk_test_configured');

    expect($account->refresh()->isOffered())->toBeFalse();

    config()->set('services.stripe.webhook_secret', 'whsec_configured');

    expect($account->refresh()->isOffered())->toBeTrue();
});

it('tells the console which half of the pair is missing', function (): void {
    [$admin] = settlementAdminOperator();

    config()->set('services.stripe.secret', 'sk_test_abcd');
    config()->set('services.stripe.webhook_secret', '');

    $this->actingAs($admin)
        ->get('http://admin.settlement.test/admin/settlement-accounts')
        ->assertInertia(fn (AssertableInertia $page) => $page
            // `configured` is the pair; the two halves are reported apart so
            // the card can name the one that is missing rather than claim the
            // key is absent when it is not.
            ->where('stripeSetup.configured', false)
            ->where('stripeSetup.secretKeySet', true)
            ->where('stripeSetup.webhookSecretSet', false)
            ->where('stripeSetup.lastFour', 'abcd'));
});

it('accepts a restricted key from the console', function (string $secret, string $mode): void {
    // The Stripe CLI's login mints restricted keys, and an operator should be
    // able to paste one rather than go find a full secret key.
    [$admin] = settlementAdminOperator();

    $this->actingAs($admin)
        ->put('http://admin.settlement.test/admin/settlement-accounts/stripe/settings', [
            'secretKey' => $secret,
            'webhookSecret' => 'whsec_console',
            'publishableKey' => null,
        ])
        ->assertSessionHasNoErrors();

    expect(StripeSettings::query()->sole()->secret_key)->toBe($secret)
        ->and(app(StripeCredentials::class)->mode())->toBe($mode);
})->with([
    'a restricted sandbox key' => ['rk_test_restricted_1234', 'test'],
    'a restricted live key' => ['rk_live_restricted_wxyz', 'live'],
]);

it('returns a validation error when connecting a second live account of the same provider over HTTP', function (): void {
    [$admin, $brand] = settlementAdminOperator();

    $this->actingAs($admin)
        ->post('http://admin.settlement.test/admin/settlement-accounts/mollie', [
            'brand_id' => $brand->id,
            'api_key' => 'live_key_1234567890',
        ])
        ->assertRedirect();

    $this->actingAs($admin)
        ->post('http://admin.settlement.test/admin/settlement-accounts/mollie', [
            'brand_id' => $brand->id,
            'api_key' => 'live_key_0987654321',
        ])
        ->assertSessionHasErrors('provider');

    expect(SettlementAccount::withoutBrandScope()->where('brand_id', $brand->id)->count())->toBe(1);
});

it('refuses a second live account of the same provider', function (): void {
    [$admin, $brand] = settlementAdminOperator();

    $this->actingAs($admin)
        ->post('http://admin.settlement.test/admin/settlement-accounts/mollie', [
            'brand_id' => $brand->id,
            'api_key' => 'live_key_1234567890',
        ])
        ->assertRedirect();

    // Exercised through the Action directly, the way `ConnectSettlementAccount`
    // itself throws it — the friendly `back()->withErrors()` at the HTTP
    // boundary is covered by the test above.
    expect(fn () => app(ConnectSettlementAccount::class)->handle(
        $brand->id,
        SettlementAccount::PROVIDER_MOLLIE,
        credentials: ['api_key' => 'live_key_0987654321'],
    ))->toThrow(BrandAlreadyHasLiveProviderException::class);

    expect(SettlementAccount::withoutBrandScope()->where('brand_id', $brand->id)->count())->toBe(1);

    // A different provider for the same brand is legal now (ADR-0046): the
    // admin console connects it right through the same HTTP endpoint shape.
    app()->instance(StripeApi::class, new SettlementAdminTestFakeStripe);

    $this->actingAs($admin)
        ->post('http://admin.settlement.test/admin/settlement-accounts/stripe', [
            'brand_id' => $brand->id,
        ])
        ->assertRedirect();

    expect(SettlementAccount::withoutBrandScope()->where('brand_id', $brand->id)->count())->toBe(2);
});

it('disconnects the live account and falls back to manual booking', function (): void {
    [$admin, $brand] = settlementAdminOperator();

    $account = SettlementAccount::factory()->create([
        'brand_id' => $brand->id,
        'provider' => SettlementAccount::PROVIDER_MOLLIE,
        'credentials' => ['api_key' => 'k'],
    ]);

    $this->actingAs($admin)
        ->post('http://admin.settlement.test/admin/settlement-accounts/'.$account->id.'/disconnect')
        ->assertRedirect();

    expect($account->refresh()->disconnected_at)->not->toBeNull()
        ->and(SettlementAccount::liveAccountsFor($brand->id))->toBeEmpty();
});

/**
 * #222: this page is where selling is switched on for a brand, and a brand
 * whose checkout resolves neither the AGB nor the Widerrufsbelehrung sells
 * anyway — the operator's ruling is "warn only, but loudly". Compliance
 * owns that fact and Commerce may not ask it directly (ADR-0004), so the
 * page declares `admin.settlement-accounts` and renders what comes back.
 */
it('carries Compliance\'s missing-legal-text warning for a brand that sells without one', function (): void {
    [$admin, $brand] = settlementAdminOperator();

    $this->actingAs($admin)
        ->get('http://admin.settlement.test/admin/settlement-accounts')
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($brand): void {
            $notice = collect($page->toArray()['props']['slots'])
                ->firstWhere('component', 'compliance/CheckoutLegalTextGapNotice');

            expect($notice)->not->toBeNull()
                ->and($notice['props']['policiesUrl'])->toBe('/admin/policies')
                ->and(collect($notice['props']['roles'])->pluck('slug')->all())->toBe(['terms', 'withdrawal'])
                ->and(collect($notice['props']['gaps'])->firstWhere('brandId', (string) $brand->getKey()))
                ->toMatchArray(['missingSlugs' => ['terms', 'withdrawal']]);
        });
});

it('lists legal-text gaps only for the brands in the console scope, never another operator\'s', function (): void {
    [$admin, $brand] = settlementAdminOperator();
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory(), 'slug' => 'gap-foreign']);

    $this->actingAs($admin)
        ->get('http://admin.settlement.test/admin/settlement-accounts')
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($brand, $foreign): void {
            $notice = collect($page->toArray()['props']['slots'])
                ->firstWhere('component', 'compliance/CheckoutLegalTextGapNotice');
            $ids = collect($notice['props']['gaps'])->pluck('brandId')->all();

            expect($ids)->toContain((string) $brand->getKey())
                ->and($ids)->not->toContain((string) $foreign->getKey());
        });
});

it('refuses a settlement account or commerce settings for a brand outside the console scope', function (): void {
    // `manage-settlement-account` is operator-only, so the brand user
    // cannot hold it; a foreign operator's brand is what stays out of reach.
    [$admin] = settlementAdminOperator();
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory(), 'slug' => 'vb-foreign']);

    $this->actingAs($admin)
        ->from('http://admin.settlement.test/admin/settlement-accounts')
        ->post('http://admin.settlement.test/admin/settlement-accounts/mollie', ['brand_id' => $foreign->getKey()])
        ->assertSessionHasErrors('brand_id');

    $this->actingAs($admin)
        ->put("http://admin.settlement.test/admin/brands/{$foreign->getKey()}/commerce-settings", ['reversalRepaymentDays' => 14])
        ->assertNotFound();
});

/*
 * ADR-0071 point 1/6: bank transfer and pay at the entrance are switched on
 * by connecting their row and off by disconnecting it; the bank details are
 * validated here and read nowhere but in this console.
 */
it('connects bank transfer with validated, normalised details and emits the contract event', function (): void {
    [$admin, $brand] = settlementAdminOperator();
    Event::fake([SettlementAccountConnected::class]);

    $this->actingAs($admin)
        ->post('http://admin.settlement.test/admin/settlement-accounts/bank-transfer', [
            'brandId' => $brand->id,
            'checkoutLabel' => '',
            'accountHolder' => 'SXLAN e.V.',
            'iban' => 'de89 3704 0044 0532 0130 00',
            'bic' => 'cobadeffxxx',
            'bankName' => 'Commerzbank',
            'paymentWindowDays' => 10,
        ])
        ->assertRedirect();

    $account = SettlementAccount::withoutBrandScope()->where('brand_id', $brand->id)->sole();

    expect($account->provider)->toBe('bank_transfer')
        ->and($account->checkout_label)->toBeNull()
        ->and($account->details)->toBe([
            'account_holder' => 'SXLAN e.V.',
            'iban' => 'DE89370400440532013000',
            'bic' => 'COBADEFFXXX',
            'bank_name' => 'Commerzbank',
            'payment_window_days' => 10,
        ]);
    Event::assertDispatched(SettlementAccountConnected::class, fn (SettlementAccountConnected $e): bool => $e->provider === 'bank_transfer');
});

it('refuses an IBAN whose checksum fails and connects nothing', function (): void {
    [$admin, $brand] = settlementAdminOperator();

    $this->actingAs($admin)
        ->from('http://admin.settlement.test/admin/settlement-accounts')
        ->post('http://admin.settlement.test/admin/settlement-accounts/bank-transfer', [
            'brandId' => $brand->id,
            'accountHolder' => 'SXLAN e.V.',
            'iban' => 'DE89370400440532013001',
            'bankName' => 'Commerzbank',
            'paymentWindowDays' => 7,
        ])
        ->assertSessionHasErrors('iban');

    expect(SettlementAccount::withoutBrandScope()->where('brand_id', $brand->id)->exists())->toBeFalse();
});

it('connects pay at the entrance with its optional sentence and caps it at 500 characters', function (): void {
    [$admin, $brand] = settlementAdminOperator();

    $this->actingAs($admin)
        ->from('http://admin.settlement.test/admin/settlement-accounts')
        ->post('http://admin.settlement.test/admin/settlement-accounts/on-site', [
            'brandId' => $brand->id,
            'instructions' => str_repeat('x', 501),
        ])
        ->assertSessionHasErrors('instructions');

    $this->actingAs($admin)
        ->post('http://admin.settlement.test/admin/settlement-accounts/on-site', [
            'brandId' => $brand->id,
            'checkoutLabel' => 'Abendkasse',
            'instructions' => 'Kasse im Foyer',
        ])
        ->assertRedirect();

    $account = SettlementAccount::withoutBrandScope()->where('brand_id', $brand->id)->sole();
    expect($account->provider)->toBe('on_site')
        ->and($account->checkout_label)->toBe('Abendkasse')
        ->and($account->details)->toBe(['instructions' => 'Kasse im Foyer']);
});

it('refuses a deferred provider for a brand outside the console scope', function (): void {
    [$admin] = settlementAdminOperator();
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory(), 'slug' => 'dd-foreign']);

    $this->actingAs($admin)
        ->from('http://admin.settlement.test/admin/settlement-accounts')
        ->post('http://admin.settlement.test/admin/settlement-accounts/on-site', ['brandId' => $foreign->getKey()])
        ->assertSessionHasErrors('brandId');

    expect(SettlementAccount::withoutBrandScope()->where('brand_id', $foreign->getKey())->exists())->toBeFalse();
});

it('shows a deferred row\'s details in the console', function (): void {
    [$admin] = settlementAdminOperator();
    SettlementAccount::factory()->bankTransfer(10)->create();

    $this->actingAs($admin)
        ->get('http://admin.settlement.test/admin/settlement-accounts')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('brands.0.accounts.0.provider', 'bank_transfer')
            ->where('brands.0.accounts.0.details.iban', 'DE89370400440532013000')
            ->where('brands.0.accounts.0.details.paymentWindowDays', 10));
});

it('corrects the bank details in place, and only on a row the console may see', function (): void {
    [$admin] = settlementAdminOperator();
    $account = SettlementAccount::factory()->bankTransfer()->create();

    $this->actingAs($admin)
        ->put("http://admin.settlement.test/admin/settlement-accounts/{$account->id}/details", [
            'accountHolder' => 'SXLAN e.V.',
            'iban' => 'GB82 WEST 1234 5698 7654 32',
            'bic' => null,
            'bankName' => 'Westminster',
            'paymentWindowDays' => 14,
        ])
        ->assertRedirect();

    expect($account->fresh()->details)->toMatchArray(['iban' => 'GB82WEST12345698765432', 'bic' => null, 'payment_window_days' => 14]);

    $foreignBrand = Brand::factory()->create(['operator_id' => Operator::factory(), 'slug' => 'dd-foreign-2']);
    $foreign = SettlementAccount::factory()->onSite()->create(['brand_id' => $foreignBrand->getKey()]);

    $this->actingAs($admin)
        ->put("http://admin.settlement.test/admin/settlement-accounts/{$foreign->id}/details", ['instructions' => 'x'])
        ->assertNotFound();
});

it('has no details to edit on a PSP row', function (): void {
    [$admin] = settlementAdminOperator();
    $mollie = SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_MOLLIE)->create();

    $this->actingAs($admin)
        ->put("http://admin.settlement.test/admin/settlement-accounts/{$mollie->id}/details", ['instructions' => 'x'])
        ->assertNotFound();
});

it('stops offering a deferred provider at checkout once its row is disconnected', function (): void {
    [$admin, $brand] = settlementAdminOperator();
    $account = SettlementAccount::factory()->onSite()->create();

    expect(app(OfferedSettlementAccounts::class)->forBrand($brand->id)->pluck('provider')->all())->toBe(['on_site']);

    $this->actingAs($admin)
        ->post("http://admin.settlement.test/admin/settlement-accounts/{$account->id}/disconnect")
        ->assertRedirect();

    expect(app(OfferedSettlementAccounts::class)->forBrand($brand->id))->toHaveCount(0);
});

it('403s the deferred connect routes without the manage capability', function (): void {
    [$admin, $brand] = settlementAdminOperator(['platform.access-admin']);

    $this->actingAs($admin)
        ->post('http://admin.settlement.test/admin/settlement-accounts/on-site', ['brandId' => $brand->id])
        ->assertForbidden();
});

it('preselects the console selection by listing its brand first (#379)', function (): void {
    [$admin, $brand] = settlementAdminOperator();
    Brand::factory()->create(['operator_id' => $brand->operator_id, 'name' => 'Aaa', 'slug' => 'sa-aaa']);
    $zzz = Brand::factory()->create(['operator_id' => $brand->operator_id, 'name' => 'Zzz', 'slug' => 'sa-zzz']);
    $url = 'http://admin.settlement.test/admin/settlement-accounts';

    $this->actingAs($admin)->withSession([ConsoleSelection::SESSION_BRAND => $zzz->getKey(), ConsoleSelection::SESSION_EVENT => null]);

    $this->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('selectedBrandId', $zzz->getKey())
            ->where('brands.0.id', $zzz->getKey()));

    // "All brands": nothing preselected, every brand still listed.
    $this->withSession([ConsoleSelection::SESSION_BRAND => null, ConsoleSelection::SESSION_EVENT => null]);
    $this->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('selectedBrandId', null)
            ->where('brands', fn ($brands) => collect($brands)->pluck('name')->contains('Aaa') && collect($brands)->pluck('name')->contains('Zzz')));
});

/**
 * #372: the console's limits on the transfer window (1 to 60 days), a second
 * connect of the same deferred provider, and the on-site details PUT.
 */
function bankTransferPayload(string $brandId, int $window): array
{
    return [
        'brandId' => $brandId,
        'accountHolder' => 'SXLAN e.V.',
        'iban' => 'DE89 3704 0044 0532 0130 00',
        'bankName' => 'Commerzbank',
        'paymentWindowDays' => $window,
    ];
}

it('refuses a transfer window outside 1 to 60 days on connect and on edit, and accepts both bounds', function (int $window, bool $accepted): void {
    [$admin, $brand] = settlementAdminOperator();
    $url = 'http://admin.settlement.test/admin/settlement-accounts';
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'sa-window-'.$window]);
    $existing = SettlementAccount::factory()->bankTransfer(10)->create(['brand_id' => $other->getKey()]);

    $this->actingAs($admin)->from($url)
        ->post($url.'/bank-transfer', bankTransferPayload($brand->id, $window));

    $exists = SettlementAccount::withoutBrandScope()->where('brand_id', $brand->id)->exists();

    if ($accepted) {
        expect($exists)->toBeTrue();
    } else {
        expect($exists)->toBeFalse();
        $this->actingAs($admin)->from($url)
            ->put("{$url}/{$existing->id}/details", Arr::except(bankTransferPayload($brand->id, $window), 'brandId'))
            ->assertSessionHasErrors('paymentWindowDays');
        expect($existing->fresh()->details['payment_window_days'])->toBe(10);
    }
})->with([
    'zero' => [0, false],
    'negative' => [-3, false],
    'over the maximum' => [61, false],
    'minimum' => [1, true],
    'maximum' => [60, true],
]);

it('refuses a second live row of the same deferred provider and keeps the first', function (): void {
    [$admin, $brand] = settlementAdminOperator();
    $url = 'http://admin.settlement.test/admin/settlement-accounts';

    $this->actingAs($admin)->post($url.'/bank-transfer', bankTransferPayload($brand->id, 7))->assertRedirect();
    $first = SettlementAccount::withoutBrandScope()->where('brand_id', $brand->id)->sole();

    $this->actingAs($admin)->from($url)
        ->post($url.'/bank-transfer', bankTransferPayload($brand->id, 14))
        ->assertSessionHasErrors('provider');

    $this->actingAs($admin)->post($url.'/on-site', ['brandId' => $brand->id, 'instructions' => 'Foyer'])->assertRedirect();
    $this->actingAs($admin)->from($url)
        ->post($url.'/on-site', ['brandId' => $brand->id, 'instructions' => 'Anderes Foyer'])
        ->assertSessionHasErrors('provider');

    $rows = SettlementAccount::withoutBrandScope()->where('brand_id', $brand->id)->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->firstWhere('provider', 'bank_transfer')->id)->toBe($first->id)
        ->and($rows->firstWhere('provider', 'bank_transfer')->details['payment_window_days'])->toBe(7)
        ->and($rows->firstWhere('provider', 'on_site')->details)->toBe(['instructions' => 'Foyer']);
});

it('edits the on-site sentence in place, clears it, and caps it at 500 characters', function (): void {
    [$admin] = settlementAdminOperator();
    $account = SettlementAccount::factory()->onSite()->create();
    $url = "http://admin.settlement.test/admin/settlement-accounts/{$account->id}/details";

    $this->actingAs($admin)->put($url, ['instructions' => 'Kasse im Foyer'])->assertRedirect();
    expect($account->fresh()->details)->toBe(['instructions' => 'Kasse im Foyer']);

    $this->actingAs($admin)->from('http://admin.settlement.test/admin/settlement-accounts')
        ->put($url, ['instructions' => str_repeat('x', 501)])
        ->assertSessionHasErrors('instructions');
    expect($account->fresh()->details)->toBe(['instructions' => 'Kasse im Foyer']);

    $this->actingAs($admin)->put($url, ['instructions' => null])->assertRedirect();
    expect($account->fresh()->details['instructions'] ?? null)->toBeNull();
});
