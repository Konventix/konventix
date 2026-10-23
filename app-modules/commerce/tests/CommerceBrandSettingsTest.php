<?php

declare(strict_types=1);

use Konventix\Commerce\Models\CommerceBrandSettings;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\RepaymentWindow;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The brand's repayment window (ADR-0057 point 4): how many days a payer has
 * to put back money that was reversed before
 * `commerce:cancel-unpaid-reversals` cancels the order. Seven days unless the
 * brand says otherwise — most SEPA returns are a wrong mandate or an empty
 * account, fixed the day the payer is told, and an immediate cancellation
 * would punish a bank error.
 */
/**
 * @return array{0: User, 1: Brand}
 */
function commerceSettingsOperator(array $permissions = ['platform.access-admin', 'commerce.manage-brand-settings']): array
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.commerce-settings.test'])->save();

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

it('gives a brand with no settings row the seven-day default', function (): void {
    $brand = $this->withBrand();

    expect(app(RepaymentWindow::class)->daysFor($brand->id))->toBe(RepaymentWindow::DEFAULT_DAYS)
        ->and(RepaymentWindow::DEFAULT_DAYS)->toBe(7);
});

it('lets a brand override the repayment window, and the deadline follows it', function (): void {
    $brand = $this->withBrand();

    CommerceBrandSettings::factory()->create([
        'brand_id' => $brand->id,
        'reversal_repayment_days' => 21,
    ]);

    $window = app(RepaymentWindow::class);

    expect($window->daysFor($brand->id))->toBe(21)
        ->and($window->dueOnFrom(now(), $brand->id)->toDateString())
        ->toBe(now()->startOfDay()->addDays(21)->toDateString());
});

it('shows the payment-window card on the brand edit page, read through the settings Query (#434)', function (): void {
    // A brand role's view of the console: it may see the brand and save its
    // settings, and holds nothing of the operator-only settlement route.
    [$admin, $brand] = commerceSettingsOperator(['platform.access-admin', 'platform.view-brands', 'commerce.manage-brand-settings']);

    CommerceBrandSettings::factory()->create(['brand_id' => $brand->id, 'reversal_repayment_days' => 14]);

    $this->actingAs($admin)
        ->get('http://admin.commerce-settings.test/admin/brands/'.$brand->id.'/edit')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/brands/Edit')
            ->has('settingsCards', 1)
            ->where('settingsCards.0.component', 'commerce/admin/CommerceBrandSettingsCard')
            ->where('settingsCards.0.props.brandId', $brand->id)
            ->where('settingsCards.0.props.settings.reversalRepaymentDays', 14));
});

it('leaves the payment-window card off the brand edit page without the brand-settings capability (#434)', function (): void {
    [$admin, $brand] = commerceSettingsOperator(['platform.access-admin', 'platform.view-brands', 'commerce.manage-settlement-account']);

    $this->actingAs($admin)
        ->get('http://admin.commerce-settings.test/admin/brands/'.$brand->id.'/edit')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('settingsCards', 0));
});

it('no longer carries the payment window on the settlement-accounts page (#434)', function (): void {
    [$admin] = commerceSettingsOperator(['platform.access-admin', 'commerce.manage-settlement-account']);

    $this->actingAs($admin)
        ->get('http://admin.commerce-settings.test/admin/settlement-accounts')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->missing('brands.0.commerceSettings'));
});

it('lets a brand role with only manage-brand-settings change its own brand, and 404s a sister brand (#434)', function (): void {
    [, $brand] = commerceSettingsOperator();
    $sister = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'sister-brand']);
    $person = brandConsoleUser($brand, ['platform.access-admin', 'commerce.manage-brand-settings']);

    $this->actingAs($person)
        ->from('http://admin.commerce-settings.test/admin/brands/'.$brand->id.'/edit')
        ->put('http://admin.commerce-settings.test/admin/brands/'.$brand->id.'/commerce-settings', ['reversalRepaymentDays' => 21])
        ->assertRedirect('http://admin.commerce-settings.test/admin/brands/'.$brand->id.'/edit');

    expect(app(RepaymentWindow::class)->daysFor($brand->id))->toBe(21);

    $this->actingAs($person)
        ->put('http://admin.commerce-settings.test/admin/brands/'.$sister->id.'/commerce-settings', ['reversalRepaymentDays' => 30])
        ->assertNotFound();

    expect(app(RepaymentWindow::class)->daysFor($sister->id))->toBe(RepaymentWindow::DEFAULT_DAYS);
});

it('saves a new repayment window from the console', function (): void {
    [$admin, $brand] = commerceSettingsOperator();

    $this->actingAs($admin)
        ->put('http://admin.commerce-settings.test/admin/brands/'.$brand->id.'/commerce-settings', [
            'reversalRepaymentDays' => 30,
        ])
        ->assertRedirect();

    expect(app(RepaymentWindow::class)->daysFor($brand->id))->toBe(30)
        ->and(CommerceBrandSettings::withoutBrandScope()->where('brand_id', $brand->id)->count())->toBe(1);
});

it('updates the existing row rather than adding a second one', function (): void {
    [$admin, $brand] = commerceSettingsOperator();

    CommerceBrandSettings::factory()->create(['brand_id' => $brand->id, 'reversal_repayment_days' => 3]);

    $this->actingAs($admin)
        ->put('http://admin.commerce-settings.test/admin/brands/'.$brand->id.'/commerce-settings', [
            'reversalRepaymentDays' => 9,
        ])
        ->assertRedirect();

    expect(CommerceBrandSettings::withoutBrandScope()->where('brand_id', $brand->id)->count())->toBe(1)
        ->and(app(RepaymentWindow::class)->daysFor($brand->id))->toBe(9);
});

it('refuses a window outside one to sixty days', function (): void {
    [$admin, $brand] = commerceSettingsOperator();

    foreach ([0, 61] as $days) {
        $this->actingAs($admin)
            ->put('http://admin.commerce-settings.test/admin/brands/'.$brand->id.'/commerce-settings', [
                'reversalRepaymentDays' => $days,
            ])
            ->assertSessionHasErrors('reversalRepaymentDays');
    }

    expect(app(RepaymentWindow::class)->daysFor($brand->id))->toBe(RepaymentWindow::DEFAULT_DAYS);
});

it('403s an admin without the brand-settings capability', function (): void {
    [$admin, $brand] = commerceSettingsOperator(['platform.access-admin']);

    $this->actingAs($admin)
        ->put('http://admin.commerce-settings.test/admin/brands/'.$brand->id.'/commerce-settings', [
            'reversalRepaymentDays' => 30,
        ])
        ->assertForbidden();
});

/*
|--------------------------------------------------------------------------
| The brand's default payment method (ADR-0091 point 3, D-COM-37, #617)
|--------------------------------------------------------------------------
*/

it('gives a brand with no settings row no default payment method', function (): void {
    $brand = $this->withBrand();

    expect(CommerceBrandSettings::forBrand($brand->id)->default_payment_method)->toBeNull();
});

it('saves the default payment method from the console, next to the repayment window', function (): void {
    [$admin, $brand] = commerceSettingsOperator();

    $this->actingAs($admin)
        ->put('http://admin.commerce-settings.test/admin/brands/'.$brand->id.'/commerce-settings', [
            'reversalRepaymentDays' => 14,
            'defaultPaymentMethod' => 'bank_transfer',
        ])
        ->assertRedirect();

    $row = CommerceBrandSettings::withoutBrandScope()->where('brand_id', $brand->id)->sole();

    expect($row->default_payment_method)->toBe('bank_transfer')
        ->and($row->reversal_repayment_days)->toBe(14);
});

it('refuses invoice and anything that is not a connectable provider as the default', function (): void {
    [$admin, $brand] = commerceSettingsOperator();

    // Invoice is a route of the order a ticket type opts into, never a
    // default for everything a brand sells (D-COM-37).
    foreach (['invoice', 'manual', 'none', 'paypal', 'Stripe'] as $key) {
        $this->actingAs($admin)
            ->put('http://admin.commerce-settings.test/admin/brands/'.$brand->id.'/commerce-settings', [
                'reversalRepaymentDays' => 7,
                'defaultPaymentMethod' => $key,
            ])
            ->assertSessionHasErrors('defaultPaymentMethod');
    }

    expect(CommerceBrandSettings::withoutBrandScope()->where('brand_id', $brand->id)->count())->toBe(0);
});

it('keeps the default when a form that does not know it saves, and clears it for an explicit null', function (): void {
    [$admin, $brand] = commerceSettingsOperator();

    CommerceBrandSettings::factory()->create(['brand_id' => $brand->id, 'default_payment_method' => 'stripe']);

    // The repayment-window form of before this field existed.
    $this->actingAs($admin)
        ->put('http://admin.commerce-settings.test/admin/brands/'.$brand->id.'/commerce-settings', [
            'reversalRepaymentDays' => 21,
        ])
        ->assertRedirect();

    expect(CommerceBrandSettings::withoutBrandScope()->where('brand_id', $brand->id)->sole()->default_payment_method)->toBe('stripe');

    $this->actingAs($admin)
        ->put('http://admin.commerce-settings.test/admin/brands/'.$brand->id.'/commerce-settings', [
            'reversalRepaymentDays' => 21,
            'defaultPaymentMethod' => null,
        ])
        ->assertRedirect();

    expect(CommerceBrandSettings::withoutBrandScope()->where('brand_id', $brand->id)->sole()->default_payment_method)->toBeNull();
});

it('offers the card the brand\'s providers, marks the connected ones and never offers invoice', function (): void {
    config()->set('services.stripe.secret', 'sk_test_card');
    config()->set('services.stripe.webhook_secret', 'whsec_card');
    [$admin, $brand] = commerceSettingsOperator(['platform.access-admin', 'platform.view-brands', 'commerce.manage-brand-settings']);

    // Stripe is saved as the default and then disconnected: the value stays
    // and simply stops matching (ADR-0091 point 3), so the card still lists
    // it, as not connected.
    CommerceBrandSettings::factory()->create(['brand_id' => $brand->id, 'default_payment_method' => 'stripe']);
    SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_STRIPE)->disconnected()->create(['brand_id' => $brand->id]);
    SettlementAccount::factory()->bankTransfer()->create(['brand_id' => $brand->id]);

    $this->actingAs($admin)
        ->get('http://admin.commerce-settings.test/admin/brands/'.$brand->id.'/edit')
        ->assertOk()
        ->assertInertia(function ($page): void {
            $page->where('settingsCards.0.props.settings.defaultPaymentMethod', 'stripe');

            $methods = collect($page->toArray()['props']['settingsCards'][0]['props']['paymentMethods']);

            expect($methods->pluck('key')->all())->toBe(['stripe', 'mollie', 'unzer', 'bank_transfer', 'on_site'])
                ->and($methods->firstWhere('key', 'stripe')['connected'])->toBeFalse()
                ->and($methods->firstWhere('key', 'bank_transfer')['connected'])->toBeTrue();
        });
});
