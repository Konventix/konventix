<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Konventix\Messaging\Mail\MailQuota;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Messaging\Queries\MailSettingsQuery;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * The operator zone's mail budget card (step-5 §6, R70, §11.3): one
 * operator-wide figure for the shared transport with its brands named, plus
 * one budget per brand with its own transport, whatever brand the console
 * has picked.
 */
function mailQuotaCardUrl(): string
{
    return 'http://admin.dash-quota.test/admin/dashboard/messaging/mail-quota';
}

it('lists the budgets of every brand of the operator, not only the picked one', function (): void {
    [$operator, $admin] = dashboardConsoleOperator(['messaging.manage-sender-identity'], 'admin.dash-quota.test');
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'Quota A']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'Quota B']);

    $response = dashboardCardResponse($admin, mailQuotaCardUrl(), [ConsoleSelection::SESSION_BRAND => $a->getKey()]);

    $response->assertOk();
    $names = collect($response->json('budgets'))->flatMap(fn (array $budget): array => $budget['brandNames'])->all();

    expect($names)->toContain('Quota A', 'Quota B');
});

it('gives a brand with its own mail transport its own budget next to the shared one', function (): void {
    config(['messaging.mail_quota.per_hour' => 100, 'messaging.mail_quota.per_day' => 500]);
    [$operator, $admin] = dashboardConsoleOperator(['messaging.manage-sender-identity'], 'admin.dash-quota.test');
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'Quota A']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'Quota B']);
    BrandMailSettings::factory()->withTransport(['transport' => 'array'])->create([
        'brand_id' => $a->getKey(),
        'mail_quota_per_hour' => 20,
    ]);
    $quota = app(MailQuota::class);
    $quota->record($a->getKey());
    $quota->record($a->getKey());
    $quota->record($b->getKey());

    $budgets = collect(dashboardCardResponse($admin, mailQuotaCardUrl())->assertOk()->json('budgets'))->keyBy('key');

    expect($budgets)->toHaveCount(2)
        ->and($budgets[$a->getKey()])->toMatchArray([
            'label' => 'Quota A',
            'shared' => false,
            'brandNames' => ['Quota A'],
            'hourUsed' => 2,
            'hourLimit' => 20,
        ])
        ->and($budgets[MailQuota::SHARED_SCOPE]['shared'])->toBeTrue()
        ->and($budgets[MailQuota::SHARED_SCOPE]['hourUsed'])->toBe(1)
        ->and($budgets[MailQuota::SHARED_SCOPE]['hourLimit'])->toBe(100)
        ->and($budgets[MailQuota::SHARED_SCOPE]['brandNames'])->toContain('Quota B')
        ->and($budgets[MailQuota::SHARED_SCOPE]['brandNames'])->not->toContain('Quota A');
});

it('refuses the figures without the capability', function (): void {
    Log::spy();
    [, $other] = dashboardConsoleOperator([], 'admin.dash-quota.test');

    dashboardCardResponse($other, mailQuotaCardUrl())->assertForbidden();
    assertAuthorizationDeniedLogged(MailSettingsQuery::class);
});

it('gives a brand user holding the capability only their own brand\'s budget', function (): void {
    [$operator] = dashboardConsoleOperator([], 'admin.dash-quota.test');
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'Quota Mine']);
    $sibling = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'Quota Sibling']);
    BrandMailSettings::factory()->withTransport(['transport' => 'array'])->create(['brand_id' => $sibling->getKey()]);
    $user = brandConsoleUser($mine, ['platform.access-admin', 'messaging.manage-sender-identity']);

    $budgets = collect(dashboardCardResponse($user, mailQuotaCardUrl())->assertOk()->json('budgets'));

    expect($budgets->flatMap(fn (array $budget): array => $budget['brandNames'])->all())->toBe(['Quota Mine'])
        ->and($budgets->pluck('key')->all())->not->toContain($sibling->getKey());
});
