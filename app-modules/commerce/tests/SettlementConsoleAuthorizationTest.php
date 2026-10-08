<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Konventix\Commerce\Actions\ConnectSettlementAccount;
use Konventix\Commerce\Actions\DeleteStripeSettings;
use Konventix\Commerce\Actions\DisconnectSettlementAccount;
use Konventix\Commerce\Actions\SaveBookkeepingSettings;
use Konventix\Commerce\Actions\SaveStripeSettings;
use Konventix\Commerce\Actions\UpdateSettlementAccountDetails;
use Konventix\Commerce\Actions\UpdateSettlementAccountLabel;
use Konventix\Commerce\Data\OnSiteDetailsData;
use Konventix\Commerce\Data\SaveStripeSettingsData;
use Konventix\Commerce\Data\UpdateSettlementAccountLabelData;
use Konventix\Commerce\Models\BookkeepingSettings;
use Konventix\Commerce\Models\CommerceBrandSettings;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Models\StripeSettings;
use Konventix\Commerce\Queries\BookkeepingSettingsQuery;
use Konventix\Commerce\Queries\SettlementAccountsQuery;
use Konventix\Commerce\Queries\SettlementBrandSettingsQuery;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleScope;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0015 for the operator-level money console (Commerce spec §3.1): one
 * denial and one allow per Action, then the Queries' row scope. The console
 * behaviour itself stays pinned by SettlementAccountAdminTest,
 * StripeCredentialsTest and BookkeepingExportTest.
 */

/**
 * An operator whose admin holds both operator-only capabilities, and one of
 * its brands. `commerceOperator()` grants the permissions the way
 * `permissions:sync` materialises them, at operator scope.
 *
 * @return array{0: Operator, 1: User, 2: Brand}
 */
function settlementConsoleSetUp(): array
{
    [$operator, $admin] = commerceOperator([
        'platform.access-admin',
        'commerce.manage-settlement-account',
        'commerce.export-bookkeeping',
    ]);

    return [$operator, $admin, Brand::factory()->for($operator)->create()];
}

/**
 * Signs `$admin` in the way the console middleware leaves a request: the
 * operator's permission team, and a resolved `ConsoleScope`.
 */
function settlementConsoleSignIn(Operator $operator, User $admin): void
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();

    test()->actingAs($admin->fresh());
    app(ConsoleScope::class)->resolve($operator, $admin);
}

function settlementConsoleForeignBrand(string $slug): Brand
{
    return Brand::factory()->create(['operator_id' => Operator::factory(), 'slug' => $slug]);
}

function settlementConsoleBookkeepingAttributes(): array
{
    return [
        'consultant_number' => 1234,
        'client_number' => 55,
        'gl_account_length' => 4,
        'debtor_account' => '10000',
        'revenue_standard' => '8400',
        'revenue_reduced' => '8300',
        'revenue_reverse_charge' => '8336',
        'revenue_small_business' => '8195',
    ];
}

it('refuses ConnectSettlementAccount without ManageSettlementAccount, audited', function (): void {
    $brand = Brand::factory()->create();

    commerceAssertDenied(ConnectSettlementAccount::class, (string) $brand->getKey(), SettlementAccount::PROVIDER_MOLLIE, 'Mollie', null, ['api_key' => 'test_key_123']);

    expect(SettlementAccount::withoutBrandScope()->count())->toBe(0);
});

it('refuses DisconnectSettlementAccount without ManageSettlementAccount, audited', function (): void {
    $brand = Brand::factory()->create();
    $account = SettlementAccount::factory()->create(['brand_id' => $brand->getKey(), 'provider' => SettlementAccount::PROVIDER_MOLLIE]);

    commerceAssertDenied(DisconnectSettlementAccount::class, $account);

    expect($account->fresh()->disconnected_at)->toBeNull();
});

it('refuses UpdateSettlementAccountDetails without ManageSettlementAccount, audited', function (): void {
    $brand = Brand::factory()->create();
    $account = SettlementAccount::factory()->onSite('Before')->create(['brand_id' => $brand->getKey()]);

    commerceAssertDenied(UpdateSettlementAccountDetails::class, $account, new OnSiteDetailsData(instructions: 'After'));

    expect($account->fresh()->details['instructions'])->toBe('Before');
});

it('refuses UpdateSettlementAccountLabel without ManageSettlementAccount, audited', function (): void {
    $brand = Brand::factory()->create();
    $account = SettlementAccount::factory()->create(['brand_id' => $brand->getKey(), 'provider' => SettlementAccount::PROVIDER_MOLLIE, 'checkout_label' => 'Before']);

    commerceAssertDenied(UpdateSettlementAccountLabel::class, $account, new UpdateSettlementAccountLabelData(checkoutLabel: 'After'));

    expect($account->fresh()->checkout_label)->toBe('Before');
});

it('refuses SaveStripeSettings without ManageSettlementAccount, audited', function (): void {
    $operator = Operator::factory()->create();

    commerceAssertDenied(SaveStripeSettings::class, (string) $operator->getKey(), new SaveStripeSettingsData('sk_test_denied_0001', 'whsec_denied', null));

    expect(StripeSettings::query()->count())->toBe(0)
        ->and(AuditLogEntry::query()->where('action', 'commerce.stripe-settings.saved')->exists())->toBeFalse();
});

it('refuses DeleteStripeSettings without ManageSettlementAccount, audited', function (): void {
    $operator = Operator::factory()->create();
    StripeSettings::factory()->create(['operator_id' => $operator->getKey()]);

    commerceAssertDenied(DeleteStripeSettings::class, (string) $operator->getKey());

    expect(StripeSettings::query()->where('operator_id', $operator->getKey())->exists())->toBeTrue();
});

it('refuses SaveBookkeepingSettings without ExportBookkeeping, audited', function (): void {
    $operator = Operator::factory()->create();

    commerceAssertDenied(SaveBookkeepingSettings::class, (string) $operator->getKey(), settlementConsoleBookkeepingAttributes());

    expect(BookkeepingSettings::query()->count())->toBe(0);
});

it('lets an operator admin connect an account for a brand of their operator, and refuses a foreign brand', function (): void {
    [$operator, $admin, $brand] = settlementConsoleSetUp();
    $foreign = settlementConsoleForeignBrand('scx-foreign-connect');

    // Capability held, but no console request resolved a scope: refused.
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();
    $this->actingAs($admin->fresh());

    expect(fn () => app(ActionDispatcher::class)->dispatch(ConnectSettlementAccount::class, (string) $brand->getKey(), SettlementAccount::PROVIDER_MOLLIE, 'Mollie', null, ['api_key' => 'test_key_123']))
        ->toThrow(AuthorizationDenied::class);

    settlementConsoleSignIn($operator, $admin);

    $account = app(ActionDispatcher::class)->dispatch(
        ConnectSettlementAccount::class,
        (string) $brand->getKey(),
        SettlementAccount::PROVIDER_MOLLIE,
        label: 'Mollie',
        credentials: ['api_key' => 'test_key_123'],
    );

    expect($account->brand_id)->toBe((string) $brand->getKey())
        ->and($account->provider)->toBe(SettlementAccount::PROVIDER_MOLLIE);

    expect(fn () => app(ActionDispatcher::class)->dispatch(ConnectSettlementAccount::class, (string) $foreign->getKey(), SettlementAccount::PROVIDER_MOLLIE, 'Mollie', null, ['api_key' => 'test_key_123']))
        ->toThrow(AuthorizationDenied::class);

    expect(SettlementAccount::withoutBrandScope()->where('brand_id', $foreign->getKey())->exists())->toBeFalse();
});

it('lets an operator admin disconnect, correct and relabel an account of their operator only', function (): void {
    [$operator, $admin, $brand] = settlementConsoleSetUp();
    $mine = SettlementAccount::factory()->onSite('Before')->create(['brand_id' => $brand->getKey()]);
    $foreignBrand = settlementConsoleForeignBrand('scx-foreign-rows');
    $foreign = SettlementAccount::factory()->onSite('Foreign')->create(['brand_id' => $foreignBrand->getKey()]);
    settlementConsoleSignIn($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);

    $dispatcher->dispatch(UpdateSettlementAccountDetails::class, $mine, new OnSiteDetailsData(instructions: 'After'));
    $dispatcher->dispatch(UpdateSettlementAccountLabel::class, $mine, new UpdateSettlementAccountLabelData(checkoutLabel: 'Pay at the door'));

    expect($mine->fresh()->details['instructions'])->toBe('After')
        ->and($mine->fresh()->checkout_label)->toBe('Pay at the door');

    $dispatcher->dispatch(DisconnectSettlementAccount::class, $mine);

    expect($mine->fresh()->disconnected_at)->not->toBeNull();

    // A row of another operator's brand: the dispatcher's brand guard says 404.
    expect(fn () => $dispatcher->dispatch(DisconnectSettlementAccount::class, $foreign))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $dispatcher->dispatch(UpdateSettlementAccountLabel::class, $foreign, new UpdateSettlementAccountLabelData(checkoutLabel: 'x')))->toThrow(ModelNotFoundException::class);

    expect($foreign->fresh()->disconnected_at)->toBeNull();
});

it('lets an operator admin save and clear their own operator\'s Stripe keys, audited, and nobody else\'s', function (): void {
    [$operator, $admin] = settlementConsoleSetUp();
    $other = Operator::factory()->create();
    settlementConsoleSignIn($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);

    $saved = $dispatcher->dispatch(SaveStripeSettings::class, (string) $operator->getKey(), new SaveStripeSettingsData('sk_live_allowed_wxyz', 'whsec_allowed', null));

    expect($saved->operator_id)->toBe((string) $operator->getKey())
        ->and($saved->secret_key)->toBe('sk_live_allowed_wxyz');

    $entry = AuditLogEntry::query()->where('action', 'commerce.stripe-settings.saved')->sole();

    expect($entry->actor_user_id)->toBe((string) $admin->getKey())
        ->and($entry->context['mode'])->toBe('live')
        ->and($entry->context['last_four'])->toBe('wxyz')
        ->and(json_encode($entry->context))->not->toContain('sk_live_allowed_wxyz');

    // Another operator's row is not theirs to write or clear.
    expect(fn () => $dispatcher->dispatch(SaveStripeSettings::class, (string) $other->getKey(), new SaveStripeSettingsData('sk_test_other_0001', 'whsec_other', null)))
        ->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(DeleteStripeSettings::class, (string) $other->getKey()))
        ->toThrow(AuthorizationDenied::class);

    expect(StripeSettings::query()->where('operator_id', $other->getKey())->exists())->toBeFalse();

    $dispatcher->dispatch(DeleteStripeSettings::class, (string) $operator->getKey());

    expect(StripeSettings::query()->where('operator_id', $operator->getKey())->exists())->toBeFalse()
        ->and(AuditLogEntry::query()->where('action', 'commerce.stripe-settings.cleared')->sole()->actor_user_id)->toBe((string) $admin->getKey());
});

it('lets an operator admin save their own operator\'s bookkeeping settings, and nobody else\'s', function (): void {
    [$operator, $admin] = settlementConsoleSetUp();
    $other = Operator::factory()->create();
    settlementConsoleSignIn($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);

    $settings = $dispatcher->dispatch(SaveBookkeepingSettings::class, (string) $operator->getKey(), settlementConsoleBookkeepingAttributes());

    expect($settings->operator_id)->toBe((string) $operator->getKey())
        ->and($settings->consultant_number)->toBe(1234);

    // Saving again updates the one row instead of adding a second.
    $dispatcher->dispatch(SaveBookkeepingSettings::class, (string) $operator->getKey(), [...settlementConsoleBookkeepingAttributes(), 'client_number' => 77]);

    expect(BookkeepingSettings::query()->where('operator_id', $operator->getKey())->count())->toBe(1)
        ->and(BookkeepingSettings::forOperator((string) $operator->getKey())->client_number)->toBe(77);

    expect(fn () => $dispatcher->dispatch(SaveBookkeepingSettings::class, (string) $other->getKey(), settlementConsoleBookkeepingAttributes()))
        ->toThrow(AuthorizationDenied::class);

    expect(BookkeepingSettings::query()->where('operator_id', $other->getKey())->exists())->toBeFalse();
});

it('lets a system actor through every row rule of the money console', function (): void {
    $operator = Operator::factory()->create();
    $brand = Brand::factory()->for($operator)->create();
    $system = app(ActionDispatcher::class)->as(Actor::system('commerce:test'));

    $account = $system->dispatch(ConnectSettlementAccount::class, (string) $brand->getKey(), SettlementAccount::PROVIDER_MOLLIE, 'Mollie', null, ['api_key' => 'test_key_123']);
    $system->dispatch(SaveStripeSettings::class, (string) $operator->getKey(), new SaveStripeSettingsData('sk_test_system_0001', 'whsec_system', null));
    $system->dispatch(SaveBookkeepingSettings::class, (string) $operator->getKey(), settlementConsoleBookkeepingAttributes());
    $system->dispatch(DisconnectSettlementAccount::class, $account);

    expect($account->fresh()->disconnected_at)->not->toBeNull()
        ->and(StripeSettings::query()->where('operator_id', $operator->getKey())->exists())->toBeTrue()
        ->and(BookkeepingSettings::query()->where('operator_id', $operator->getKey())->exists())->toBeTrue();
});

it('asks every money-console Query for its own capability', function (): void {
    $this->actingAs(User::factory()->create());
    $dispatcher = app(ActionDispatcher::class);

    foreach ([
        [SettlementAccountsQuery::class, []],
        [SettlementBrandSettingsQuery::class, []],
        [BookkeepingSettingsQuery::class, (string) Operator::factory()->create()->getKey()],
    ] as [$query, $argument]) {
        expect(fn () => $dispatcher->query($query, $argument))->toThrow(AuthorizationDenied::class);
    }
});

it('narrows the settlement account Query to the brands it is given', function (): void {
    [$operator, $admin, $brand] = settlementConsoleSetUp();
    $foreignBrand = settlementConsoleForeignBrand('scx-foreign-query');
    $mine = SettlementAccount::factory()->create(['brand_id' => $brand->getKey(), 'provider' => SettlementAccount::PROVIDER_MOLLIE]);
    $foreign = SettlementAccount::factory()->create(['brand_id' => $foreignBrand->getKey(), 'provider' => SettlementAccount::PROVIDER_MOLLIE]);
    settlementConsoleSignIn($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(SettlementAccountsQuery::class, app(ConsoleScope::class)->brandIds())->pluck('id')->all())->toBe([$mine->id])
        ->and($dispatcher->query(SettlementAccountsQuery::class, app(ConsoleScope::class)->brandIds())->find($foreign->id))->toBeNull()
        ->and($dispatcher->query(SettlementAccountsQuery::class, [])->count())->toBe(0);
});

it('narrows the brand settings Query to the brands it is given', function (): void {
    [$operator, $admin, $brand] = settlementConsoleSetUp();
    $foreignBrand = settlementConsoleForeignBrand('scx-foreign-settings');
    CommerceBrandSettings::factory()->create(['brand_id' => $brand->getKey(), 'reversal_repayment_days' => 14]);
    CommerceBrandSettings::factory()->create(['brand_id' => $foreignBrand->getKey(), 'reversal_repayment_days' => 30]);
    settlementConsoleSignIn($operator, $admin);

    $rows = app(ActionDispatcher::class)->query(SettlementBrandSettingsQuery::class, app(ConsoleScope::class)->brandIds())->get();

    expect($rows->pluck('brand_id')->all())->toBe([(string) $brand->getKey()])
        ->and($rows->first()->reversal_repayment_days)->toBe(14);
});

it('reads only the signed-in operator\'s bookkeeping settings row', function (): void {
    [$operator, $admin] = settlementConsoleSetUp();
    $other = Operator::factory()->create();
    BookkeepingSettings::factory()->create(['operator_id' => $operator->getKey(), 'client_number' => 11]);
    BookkeepingSettings::factory()->create(['operator_id' => $other->getKey(), 'client_number' => 22]);
    settlementConsoleSignIn($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(BookkeepingSettingsQuery::class, (string) $operator->getKey())->first()->client_number)->toBe(11)
        // Asking for another operator's row finds nothing: the builder, not the controller, is the fence.
        ->and($dispatcher->query(BookkeepingSettingsQuery::class, (string) $other->getKey())->count())->toBe(0);
});

it('answers 404 over HTTP for disconnecting or relabelling an account of another operator\'s brand', function (): void {
    [, $admin] = settlementConsoleSetUp();
    $foreignBrand = settlementConsoleForeignBrand('scx-foreign-http');
    $foreign = SettlementAccount::factory()->onSite('Foreign')->create(['brand_id' => $foreignBrand->getKey()]);

    $this->actingAs($admin)
        ->post("http://admin.commerce.test/admin/settlement-accounts/{$foreign->id}/disconnect")
        ->assertNotFound();
    $this->actingAs($admin)
        ->put("http://admin.commerce.test/admin/settlement-accounts/{$foreign->id}/label", ['checkoutLabel' => 'x'])
        ->assertNotFound();

    expect($foreign->fresh()->disconnected_at)->toBeNull()
        ->and($foreign->fresh()->checkout_label)->not->toBe('x');
});
