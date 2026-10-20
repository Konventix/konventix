<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Messaging\Queries\MailSettingsBrandQuery;
use Konventix\Messaging\Queries\MailSettingsQuery;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Spatie\Permission\PermissionRegistrar;

/**
 * The operator console's mail-settings screen (ADR-0028): sender identity,
 * quiet-hours timezone (ADR-0041) and SMTP transport per brand. The stored
 * password never travels to the browser and survives a blank re-submit.
 */
function mailSettingsOperator(array $permissions = [
    'platform.access-admin',
    'messaging.manage-sender-identity',
]): User
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.mailset.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Mail Admin',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return $admin;
}

it('lists every brand with its transport state', function (): void {
    $admin = mailSettingsOperator();
    $operator = Operator::query()->where('admin_host', 'admin.mailset.test')->sole();

    $configured = Brand::factory()->for($operator)->create(['name' => 'Configured', 'slug' => 'ms-configured']);
    Brand::factory()->for($operator)->create(['name' => 'Bare', 'slug' => 'ms-bare']);

    BrandMailSettings::factory()
        ->withTransport(['transport' => 'smtp', 'host' => 'mail.test', 'port' => 587, 'password' => 'secret'])
        ->create(['brand_id' => $configured->getKey(), 'from_address' => 'hi@configured.test']);

    $this->actingAs($admin)
        ->get('http://admin.mailset.test/admin/mail-settings')
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page): void {
            // Not an exact count: the operator factory seeds a brand of
            // its own — the two named here are what this test owns.
            $page->component('admin/mail-settings/Index')->has('brands');

            $brands = collect($page->toArray()['props']['brands'])->keyBy('name');
            expect($brands['Configured']['customTransport'])->toBeTrue()
                ->and($brands['Configured']['fromAddress'])->toBe('hi@configured.test')
                ->and($brands['Bare']['customTransport'])->toBeFalse()
                // The quota column: null means the configured default, which
                // the page receives beside the rows (Task 14).
                ->and($brands['Bare']['mailQuotaPerHour'])->toBeNull()
                ->and($page->toArray()['props']['quotaDefaults'])->toBe([
                    'perHour' => (int) config('messaging.mail_quota.per_hour'),
                    'perDay' => (int) config('messaging.mail_quota.per_day'),
                ]);
        });
});

it('shows settings on the edit page without leaking the SMTP password', function (): void {
    $admin = mailSettingsOperator();

    $brand = Brand::factory()->create(['slug' => 'ms-edit']);
    BrandMailSettings::factory()
        ->withTransport(['transport' => 'smtp', 'host' => 'mail.test', 'port' => 587, 'username' => 'mailer', 'password' => 'super-secret'])
        ->create(['brand_id' => $brand->getKey()]);

    $response = $this->actingAs($admin)
        ->get("http://admin.mailset.test/admin/mail-settings/{$brand->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/mail-settings/Edit')
            ->where('settings.smtpHost', 'mail.test')
            ->where('settings.hasSmtpPassword', true));

    expect(json_encode($response->viewData('page')))->not->toContain('super-secret');
});

it('creates the settings row for a brand that had none', function (): void {
    $admin = mailSettingsOperator();

    $brand = Brand::factory()->create(['slug' => 'ms-create']);

    $this->actingAs($admin)
        ->put("http://admin.mailset.test/admin/mail-settings/{$brand->getKey()}", [
            'fromName' => 'SXLan Crew',
            'fromAddress' => 'crew@sxlan.test',
            'replyTo' => null,
            'timezone' => 'Europe/Berlin',
            'useCustomTransport' => false,
        ])
        ->assertRedirect();

    $settings = BrandMailSettings::withoutBrandScope()->where('brand_id', $brand->getKey())->sole();
    expect($settings->from_name)->toBe('SXLan Crew')
        ->and($settings->timezone)->toBe('Europe/Berlin')
        ->and($settings->transport)->toBeNull();
});

it('keeps the stored password when the form submits none, drops transport when unchecked', function (): void {
    $admin = mailSettingsOperator();

    $brand = Brand::factory()->create(['slug' => 'ms-keep']);
    BrandMailSettings::factory()
        ->withTransport(['transport' => 'smtp', 'host' => 'mail.test', 'port' => 587, 'username' => 'mailer', 'password' => 'keep-me', 'scheme' => null])
        ->create(['brand_id' => $brand->getKey(), 'from_name' => 'Old', 'from_address' => 'old@test.test']);

    $payload = [
        'fromName' => 'New Name',
        'fromAddress' => 'new@test.test',
        'replyTo' => null,
        'timezone' => null,
        'useCustomTransport' => true,
        'smtpHost' => 'mail2.test',
        'smtpPort' => 465,
        'smtpUsername' => 'mailer2',
        'smtpPassword' => null,
        'smtpScheme' => 'smtps',
    ];

    $this->actingAs($admin)
        ->put("http://admin.mailset.test/admin/mail-settings/{$brand->getKey()}", $payload)
        ->assertRedirect();

    $settings = BrandMailSettings::withoutBrandScope()->where('brand_id', $brand->getKey())->sole();
    expect($settings->transport['password'])->toBe('keep-me')
        ->and($settings->transport['host'])->toBe('mail2.test')
        ->and($settings->transport['scheme'])->toBe('smtps');

    // Unchecking the transport drops it entirely — back to the default mailer.
    $this->actingAs($admin)
        ->put("http://admin.mailset.test/admin/mail-settings/{$brand->getKey()}", [
            ...$payload,
            'useCustomTransport' => false,
        ])
        ->assertRedirect();

    expect($settings->refresh()->transport)->toBeNull();
});

it('requires the sender-identity capability', function (): void {
    $admin = mailSettingsOperator(permissions: ['platform.access-admin']);

    $this->actingAs($admin)
        ->get('http://admin.mailset.test/admin/mail-settings')
        ->assertForbidden();
});

it('stores the sending quota overrides and shows the configured defaults beside them', function (): void {
    // Task 14: blank keeps the default; the edit page carries the defaults
    // so the form can show them as placeholders.
    config(['messaging.mail_quota.per_hour' => 100, 'messaging.mail_quota.per_day' => 500]);
    $admin = mailSettingsOperator();

    $brand = Brand::factory()->create(['slug' => 'ms-quota']);

    $this->actingAs($admin)
        ->put("http://admin.mailset.test/admin/mail-settings/{$brand->getKey()}", [
            'fromName' => 'SXLan Crew',
            'fromAddress' => 'crew@sxlan.test',
            'replyTo' => null,
            'timezone' => null,
            'useCustomTransport' => false,
            'mailQuotaPerHour' => 50,
            'mailQuotaPerDay' => null,
        ])
        ->assertRedirect();

    $settings = BrandMailSettings::withoutBrandScope()->where('brand_id', $brand->getKey())->sole();
    expect($settings->mail_quota_per_hour)->toBe(50)
        ->and($settings->mail_quota_per_day)->toBeNull();

    $this->actingAs($admin)
        ->get("http://admin.mailset.test/admin/mail-settings/{$brand->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/mail-settings/Edit')
            ->where('settings.mailQuotaPerHour', 50)
            ->where('settings.mailQuotaPerDay', null)
            ->where('quotaDefaults.perHour', 100)
            ->where('quotaDefaults.perDay', 500));
});

it('refuses a sending quota below one', function (): void {
    $admin = mailSettingsOperator();

    $brand = Brand::factory()->create(['slug' => 'ms-quota-zero']);

    $this->actingAs($admin)
        ->from("http://admin.mailset.test/admin/mail-settings/{$brand->getKey()}/edit")
        ->put("http://admin.mailset.test/admin/mail-settings/{$brand->getKey()}", [
            'fromName' => 'SXLan Crew',
            'fromAddress' => 'crew@sxlan.test',
            'replyTo' => null,
            'timezone' => null,
            'useCustomTransport' => false,
            'mailQuotaPerHour' => 0,
            'mailQuotaPerDay' => 500,
        ])
        ->assertSessionHasErrors(['mailQuotaPerHour']);

    expect(BrandMailSettings::withoutBrandScope()->where('brand_id', $brand->getKey())->exists())->toBeFalse();
});

it('404s a brand user opening a sibling brand\'s mail settings', function (): void {
    mailSettingsOperator();
    $operator = Operator::query()->where('admin_host', 'admin.mailset.test')->sole();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'vb-a']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'vb-b']);
    $user = brandConsoleUser($a, ['platform.access-admin', 'messaging.manage-sender-identity']);

    $this->actingAs($user)->get("http://admin.mailset.test/admin/mail-settings/{$b->getKey()}/edit")->assertNotFound();
    $this->actingAs($user)->get("http://admin.mailset.test/admin/mail-settings/{$a->getKey()}/edit")->assertOk();
});

it('preselects the console selection by listing its brand first (#379)', function (): void {
    $admin = mailSettingsOperator();
    $operator = Operator::query()->where('admin_host', 'admin.mailset.test')->sole();
    Brand::factory()->for($operator)->create(['name' => 'Aaa', 'slug' => 'ms-aaa']);
    $zzz = Brand::factory()->for($operator)->create(['name' => 'Zzz', 'slug' => 'ms-zzz']);
    $url = 'http://admin.mailset.test/admin/mail-settings';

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

it('404s a sibling brand\'s mail settings update before validating the payload (#370)', function (): void {
    mailSettingsOperator();
    $operator = Operator::query()->where('admin_host', 'admin.mailset.test')->sole();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'vb-inv-a']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'vb-inv-b']);
    $user = brandConsoleUser($a, ['platform.access-admin', 'messaging.manage-sender-identity']);

    // An invalid payload must not leak that the sibling exists.
    $this->actingAs($user)
        ->put("http://admin.mailset.test/admin/mail-settings/{$b->getKey()}", ['fromAddress' => 'not-an-address', 'replyTo' => 'nope'])
        ->assertNotFound();

    $this->actingAs($user)
        ->put("http://admin.mailset.test/admin/mail-settings/{$a->getKey()}", ['fromAddress' => 'not-an-address'])
        ->assertSessionHasErrors('fromAddress');
});

it('reads no mail settings and no brand on a guest console scope, and everything as a system actor (#560)', function (): void {
    mailSettingsOperator();
    $operator = Operator::query()->where('admin_host', 'admin.mailset.test')->sole();
    $brand = Brand::factory()->for($operator)->create(['slug' => 'ms-guest']);
    BrandMailSettings::factory()->create(['brand_id' => $brand->getKey()]);
    $person = Actor::fromPrincipal(User::factory()->create());
    $system = Actor::system('messaging:test');

    // A guest scope (the admin login page) reaches every brand of the
    // operator through ConsoleScope::brandIds(); a Query must not.
    app(ConsoleScope::class)->resolve($operator, null);

    expect((new MailSettingsQuery)->for($person)->count())->toBe(0)
        ->and((new MailSettingsBrandQuery)->for($person)->count())->toBe(0)
        ->and((new MailSettingsQuery)->for($system)->where('brand_id', $brand->getKey())->count())->toBe(1)
        ->and((new MailSettingsBrandQuery)->for($system)->whereKey($brand->getKey())->count())->toBe(1);
});

it('refuses the edit page and the save without the capability before it looks at the brand', function (): void {
    $admin = mailSettingsOperator(permissions: ['platform.access-admin']);
    $operator = Operator::query()->where('admin_host', 'admin.mailset.test')->sole();
    $brand = Brand::factory()->for($operator)->create(['slug' => 'ms-nocap']);

    $this->actingAs($admin)->get("http://admin.mailset.test/admin/mail-settings/{$brand->getKey()}/edit")->assertForbidden();
    $this->actingAs($admin)->put("http://admin.mailset.test/admin/mail-settings/{$brand->getKey()}", ['fromAddress' => 'not-an-address'])->assertForbidden();
});
