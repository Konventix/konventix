<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Konventix\Commerce\Actions\UpdateCommerceBrandSettings;
use Konventix\Commerce\Actions\UpdateWaitingRoomSettings;
use Konventix\Commerce\Data\CommerceBrandSettingsData;
use Konventix\Commerce\Data\WaitingRoomSettingsData;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\CommerceBrandSettings;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\WaitingRoomSettings;
use Konventix\Commerce\Providers\CommerceServiceProvider;
use Konventix\Commerce\Queries\CommerceBrandSettingsQuery;
use Konventix\Commerce\Queries\CreditNotesQuery;
use Konventix\Commerce\Queries\WaitingRoomSettingsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Permissions\MaterializeDefaultRoles;
use Spatie\Permission\PermissionRegistrar;

/**
 * Spec §5.2/§5.3: brand commerce settings, waiting-room settings and console
 * credit-note PDFs get their own capabilities, and `ManageVouchers` becomes
 * `ManageCoupons`. The migrations keep every existing role working; the
 * Actions and Queries answer to the new names.
 */
function commercePermissionCleanupMigration(string $file): object
{
    return require base_path('app-modules/commerce/database/migrations/'.$file);
}

function commercePermissionCleanupRole(string $brandId, string $name, string ...$permissions): Role
{
    $role = Role::query()->create(['name' => $name, 'guard_name' => 'web', 'brand_id' => $brandId]);

    foreach ($permissions as $permission) {
        $role->givePermissionTo(PermissionModel::query()->firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
    }

    return $role;
}

/**
 * @return list<string> role ids holding the permission, sorted
 */
function commercePermissionCleanupHolders(string $permission): array
{
    return DB::table('role_has_permissions')
        ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
        ->where('permissions.name', $permission)
        ->pluck('role_has_permissions.role_id')
        ->map(fn (mixed $id): string => (string) $id)
        ->sort()->values()->all();
}

/**
 * Signs in a console user holding exactly `$permissions` on an operator that
 * owns a fresh brand, with the console scope resolved the way the console
 * middleware does.
 *
 * @param  list<string>  $permissions
 */
function commercePermissionCleanupConsole(array $permissions): Brand
{
    [$operator, $admin] = commerceOperator(array_merge(['platform.access-admin'], $permissions));
    $brand = Brand::factory()->for($operator)->create();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();
    test()->actingAs($admin->fresh());
    app(ConsoleScope::class)->resolve($operator, $admin);

    return $brand;
}

function commercePermissionCleanupSort(array $ids): array
{
    sort($ids);

    return $ids;
}

it('names the new capabilities, keeps brand settings brand-holdable and renames vouchers to coupons', function (): void {
    expect(Permission::ManageBrandSettings->value)->toBe('commerce.manage-brand-settings')
        ->and(Permission::ManageWaitingRoom->value)->toBe('commerce.manage-waiting-room')
        ->and(Permission::ManageCoupons->value)->toBe('commerce.manage-coupons')
        ->and(Permission::tryFrom('commerce.manage-vouchers'))->toBeNull()
        ->and(Permission::operatorOnly())->not->toContain(Permission::ManageBrandSettings)
        ->and(Permission::operatorOnly())->toContain(Permission::ManageSettlementAccount);
});

it('gates the three reads on the moved capabilities', function (): void {
    expect(CommerceBrandSettingsQuery::capability())->toBe(Permission::ManageBrandSettings)
        ->and(WaitingRoomSettingsQuery::capability())->toBe(Permission::ManageWaitingRoom)
        ->and(CreditNotesQuery::capability())->toBe(Permission::ViewInvoices)
        ->and(UpdateCommerceBrandSettings::capability())->toBe(Permission::ManageBrandSettings)
        ->and(UpdateWaitingRoomSettings::capability())->toBe(Permission::ManageWaitingRoom);
});

it('grants manage-brand-settings to every role that held manage-settlement-account', function (): void {
    $brand = $this->withBrand();
    $treasury = commercePermissionCleanupRole($brand->getKey(), 'Treasury', 'commerce.manage-settlement-account');
    $both = commercePermissionCleanupRole($brand->getKey(), 'Both', 'commerce.manage-settlement-account', 'commerce.manage-products');
    $bystander = commercePermissionCleanupRole($brand->getKey(), 'Bystander', 'commerce.manage-products');

    $migration = commercePermissionCleanupMigration('2026_10_07_100000_grant_manage_brand_settings.php');
    $migration->up();
    $migration->up(); // idempotent

    expect(commercePermissionCleanupHolders('commerce.manage-brand-settings'))
        ->toBe(commercePermissionCleanupSort([(string) $treasury->getKey(), (string) $both->getKey()]))
        ->and($bystander->fresh()->hasPermissionTo('commerce.manage-brand-settings'))->toBeFalse()
        ->and(DB::table('permissions')->where('name', 'commerce.manage-brand-settings')->count())->toBe(1);
});

it('grants manage-waiting-room to every role that held manage-products', function (): void {
    $brand = $this->withBrand();
    $shop = commercePermissionCleanupRole($brand->getKey(), 'Shop', 'commerce.manage-products');
    $viewer = commercePermissionCleanupRole($brand->getKey(), 'Viewer', 'commerce.view-products');

    $migration = commercePermissionCleanupMigration('2026_10_07_100100_grant_manage_waiting_room.php');
    $migration->up();
    $migration->up(); // idempotent

    expect(commercePermissionCleanupHolders('commerce.manage-waiting-room'))->toBe([(string) $shop->getKey()])
        ->and($viewer->fresh()->hasPermissionTo('commerce.manage-waiting-room'))->toBeFalse()
        ->and(DB::table('permissions')->where('name', 'commerce.manage-waiting-room')->count())->toBe(1);
});

it('renames the manage-vouchers permission row and keeps its grants', function (): void {
    $brand = $this->withBrand();
    $role = commercePermissionCleanupRole($brand->getKey(), 'Coupons', 'commerce.manage-vouchers');
    $rowId = DB::table('permissions')->where('name', 'commerce.manage-vouchers')->value('id');

    $migration = commercePermissionCleanupMigration('2026_10_07_100200_rename_manage_vouchers_to_manage_coupons.php');
    $migration->up();
    $migration->up(); // idempotent: nothing left to rename

    expect(DB::table('permissions')->where('name', 'commerce.manage-vouchers')->exists())->toBeFalse()
        ->and(DB::table('permissions')->where('name', 'commerce.manage-coupons')->value('id'))->toBe($rowId)
        ->and($role->fresh()->hasPermissionTo('commerce.manage-coupons'))->toBeTrue();
});

it('folds the grants into an existing manage-coupons row when permissions:sync ran first', function (): void {
    $brand = $this->withBrand();
    $old = commercePermissionCleanupRole($brand->getKey(), 'Old', 'commerce.manage-vouchers');
    $new = commercePermissionCleanupRole($brand->getKey(), 'New', 'commerce.manage-coupons');

    commercePermissionCleanupMigration('2026_10_07_100200_rename_manage_vouchers_to_manage_coupons.php')->up();

    expect(DB::table('permissions')->where('name', 'commerce.manage-vouchers')->exists())->toBeFalse()
        ->and(DB::table('permissions')->where('name', 'commerce.manage-coupons')->count())->toBe(1)
        ->and(commercePermissionCleanupHolders('commerce.manage-coupons'))
        ->toBe(commercePermissionCleanupSort([(string) $old->getKey(), (string) $new->getKey()]));
});

it('does nothing when no manage-vouchers row exists', function (): void {
    $this->withBrand();

    commercePermissionCleanupMigration('2026_10_07_100200_rename_manage_vouchers_to_manage_coupons.php')->up();

    expect(DB::table('permissions')->where('name', 'commerce.manage-coupons')->exists())->toBeFalse();
});

it('gives the Shop Manager default role manage-waiting-room and nothing about invoices', function (): void {
    $brand = Brand::factory()->create(['slug' => 'permission-cleanup-shop']);

    expect(collect((new CommerceServiceProvider(app()))->defaultRoles())->first()->permissions)
        ->toContain(Permission::ManageWaitingRoom->value);

    app(MaterializeDefaultRoles::class)->handle($brand);

    $role = Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'commerce.shop-manager')->firstOrFail();
    $names = $role->permissions->pluck('name');

    expect($names)->toContain('commerce.manage-waiting-room')
        ->and($names)->not->toContain('commerce.view-invoices')
        ->and($names)->not->toContain('commerce.manage-brand-settings');
});

it('refuses UpdateCommerceBrandSettings without manage-brand-settings, audited', function (): void {
    $brand = $this->withBrand();

    commerceAssertDenied(UpdateCommerceBrandSettings::class, $brand, new CommerceBrandSettingsData(reversalRepaymentDays: 21));

    expect(CommerceBrandSettings::forBrand((string) $brand->getKey())->reversal_repayment_days)->not->toBe(21);
});

it('lets a person with manage-brand-settings save the repayment window inside a resolved console scope', function (): void {
    $brand = commercePermissionCleanupConsole(['commerce.manage-brand-settings']);

    app(ActionDispatcher::class)->dispatch(UpdateCommerceBrandSettings::class, $brand, new CommerceBrandSettingsData(reversalRepaymentDays: 21));

    expect(CommerceBrandSettings::forBrand((string) $brand->getKey())->reversal_repayment_days)->toBe(21);
});

it('refuses the repayment window to a person who only holds manage-settlement-account or manage-waiting-room', function (): void {
    $brand = commercePermissionCleanupConsole(['commerce.manage-settlement-account', 'commerce.manage-waiting-room']);

    expect(fn () => app(ActionDispatcher::class)->dispatch(UpdateCommerceBrandSettings::class, $brand, new CommerceBrandSettingsData(reversalRepaymentDays: 21)))
        ->toThrow(AuthorizationDenied::class);
});

it('refuses UpdateWaitingRoomSettings without manage-waiting-room, audited', function (): void {
    $brand = $this->withBrand();

    commerceAssertDenied(UpdateWaitingRoomSettings::class, $brand, new WaitingRoomSettingsData(admitPerInterval: 75, admissionTtlMinutes: 20));

    expect(WaitingRoomSettings::forBrand((string) $brand->getKey())->admit_per_interval)->not->toBe(75);
});

it('lets a person with manage-waiting-room save the waiting-room settings inside a resolved console scope', function (): void {
    $brand = commercePermissionCleanupConsole(['commerce.manage-waiting-room']);

    app(ActionDispatcher::class)->dispatch(UpdateWaitingRoomSettings::class, $brand, new WaitingRoomSettingsData(admitPerInterval: 50, admissionTtlMinutes: 20));

    $settings = WaitingRoomSettings::forBrand((string) $brand->getKey());
    expect($settings->admit_per_interval)->toBe(50)
        ->and($settings->admission_ttl_minutes)->toBe(20);
});

it('refuses the waiting-room settings to a person who only holds manage-products or manage-brand-settings', function (): void {
    $brand = commercePermissionCleanupConsole(['commerce.manage-products', 'commerce.manage-brand-settings']);

    expect(fn () => app(ActionDispatcher::class)->dispatch(UpdateWaitingRoomSettings::class, $brand, new WaitingRoomSettingsData(admitPerInterval: 50, admissionTtlMinutes: 20)))
        ->toThrow(AuthorizationDenied::class);
});

/**
 * A sealed credit note on disk, reachable on `admin.commerce.test`.
 */
function commercePermissionCleanupCreditNote(): CreditNote
{
    Storage::fake('invoices');
    Storage::disk('invoices')->put('permission-cleanup/credit-note.pdf', '%PDF-1.4 permission cleanup');

    $invoice = Invoice::factory()->create();

    return CreditNote::factory()->create([
        'order_id' => $invoice->order_id,
        'billing_party' => $invoice->billing_party,
        'seller' => $invoice->seller,
        'document_disk' => 'invoices',
        'document_path' => 'permission-cleanup/credit-note.pdf',
    ]);
}

it('stops the Shop Manager permission set from downloading a console credit-note PDF (ADR-0045)', function (): void {
    $this->withBrand();
    $note = commercePermissionCleanupCreditNote();

    $shopManager = collect((new CommerceServiceProvider(app()))->defaultRoles())->first()->permissions;
    [, $admin] = commerceOperator(array_merge(['platform.access-admin'], $shopManager));

    $this->actingAs($admin)
        ->get('http://admin.commerce.test/admin/credit-notes/'.$note->getKey().'/document')
        ->assertForbidden();
});

it('lets a person with view-invoices download the console credit-note PDF', function (): void {
    $this->withBrand();
    $note = commercePermissionCleanupCreditNote();

    [, $admin] = commerceOperator(['platform.access-admin', Permission::ViewInvoices->value]);

    $this->actingAs($admin)
        ->get('http://admin.commerce.test/admin/credit-notes/'.$note->getKey().'/document')
        ->assertOk()
        ->assertHeader('content-disposition', 'attachment; filename='.$note->credit_note_number.'.pdf');
});
