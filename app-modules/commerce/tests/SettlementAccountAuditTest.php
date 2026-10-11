<?php

declare(strict_types=1);

use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * #372: bank details decide where payers send money, so connecting a
 * transfer account and correcting its IBAN or holder leaves an audit row —
 * actor recorded, the IBAN masked to its last four characters (ADR-0071).
 */
/**
 * @return array{0: User, 1: Brand}
 */
function settlementAuditOperator(): array
{
    $permissions = ['platform.access-admin', 'commerce.manage-settlement-account', 'commerce.manage-brand-settings'];

    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.audit.test'])->save();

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

function settlementAuditPut(mixed $test, User $admin, SettlementAccount $account, array $overrides = []): void
{
    $test->actingAs($admin)
        ->put("http://admin.audit.test/admin/settlement-accounts/{$account->id}/details", $overrides + [
            'accountHolder' => 'SXLAN e.V.',
            'iban' => 'DE89370400440532013000',
            'bic' => 'COBADEFFXXX',
            'bankName' => 'Commerzbank',
            'paymentWindowDays' => 7,
        ])
        ->assertRedirect();
}

it('audits an IBAN correction with both numbers masked and the actor recorded', function (): void {
    [$admin] = settlementAuditOperator();
    $account = SettlementAccount::factory()->bankTransfer()->create();

    settlementAuditPut($this, $admin, $account, ['iban' => 'GB82 WEST 1234 5698 7654 32']);

    $entry = AuditLogEntry::query()->where('action', 'commerce.settlement-account.details-changed')->sole();

    expect($entry->subject_id)->toBe($account->id)
        ->and($entry->brand_id)->toBe($account->brand_id)
        ->and($entry->actor_user_id)->toBe($admin->getKey())
        ->and($entry->context)->toMatchArray(['provider' => 'bank_transfer', 'old_iban' => '**** 3000', 'new_iban' => '**** 5432', 'holder_changed' => false])
        ->and(json_encode($entry->context))->not->toContain('DE89')->not->toContain('GB82');
});

it('flags a changed holder, and stays silent for an edit that touches neither IBAN nor holder', function (): void {
    [$admin] = settlementAuditOperator();
    $account = SettlementAccount::factory()->bankTransfer()->create();

    settlementAuditPut($this, $admin, $account, ['paymentWindowDays' => 21]);
    expect(AuditLogEntry::query()->where('action', 'commerce.settlement-account.details-changed')->count())->toBe(0);

    settlementAuditPut($this, $admin, $account, ['accountHolder' => 'Neuer Verein e.V.']);

    $entry = AuditLogEntry::query()->where('action', 'commerce.settlement-account.details-changed')->sole();

    expect($entry->context['holder_changed'])->toBeTrue()
        ->and($entry->context['old_iban'])->toBe($entry->context['new_iban']);
});

it('audits connecting a bank transfer account with the IBAN masked', function (): void {
    [$admin, $brand] = settlementAuditOperator();

    $this->actingAs($admin)
        ->post('http://admin.audit.test/admin/settlement-accounts/bank-transfer', [
            'brandId' => $brand->id,
            'checkoutLabel' => '',
            'accountHolder' => 'SXLAN e.V.',
            'iban' => 'DE89 3704 0044 0532 0130 00',
            'bic' => '',
            'bankName' => 'Commerzbank',
            'paymentWindowDays' => 10,
        ])
        ->assertRedirect();

    $entry = AuditLogEntry::query()->where('action', 'commerce.settlement-account.connected')->sole();

    expect($entry->brand_id)->toBe($brand->id)
        ->and($entry->actor_user_id)->toBe($admin->getKey())
        ->and($entry->context)->toMatchArray(['provider' => 'bank_transfer', 'iban' => '**** 3000']);
});

it('audits a BIC or bank name change unmasked, while the IBAN stays masked', function (): void {
    [$admin] = settlementAuditOperator();
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $before = $account->details;

    settlementAuditPut($this, $admin, $account, ['bic' => 'GENODEF1S04', 'bankName' => 'Volksbank Beispiel']);

    $entry = AuditLogEntry::query()->where('action', 'commerce.settlement-account.details-changed')->sole();

    expect($entry->context)->toMatchArray([
        'old_bic' => $before['bic'] ?? null,
        'new_bic' => 'GENODEF1S04',
        'old_bank_name' => $before['bank_name'] ?? null,
        'new_bank_name' => 'Volksbank Beispiel',
        'holder_changed' => false,
    ])
        ->and($entry->context['old_iban'])->toBe($entry->context['new_iban'])
        ->and(json_encode($entry->context))->not->toContain('DE89');
});
