<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Laravel\Pennant\Feature;

/**
 * Registrations, types, quotas and entry conditions in the console search
 * (#677, D-SRC-06, D-SRC-09): each found by what its own list searches, shown
 * as the list shows it, inside the person's brands, refused without the list's
 * capability, with `%` and `_` literal and a fixed query count.
 */
const REG_SEARCH_VIEW = ['platform.access-admin', 'registration.view-registrations', 'registration.manage-registration-types', 'registration.manage-quotas', 'registration.manage-entry-conditions'];

/**
 * @param  list<string>  $permissions
 * @return array{0: User, 1: Brand, 2: Brand}
 */
function regSearchSetup(array $permissions = REG_SEARCH_VIEW): array
{
    [$operator, $admin] = identityConsoleAdmin($permissions);
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'reg-search-a', 'name' => 'Alpha']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'reg-search-b', 'name' => 'Beta']);

    foreach ([$a, $b] as $brand) {
        Feature::for($brand)->activate(app(ModuleGate::class)->featureName('registration'));
    }

    return [$admin, $a, $b];
}

function regSearchRegistrant(Brand $brand, string $name, string $username, string $email): string
{
    $id = (string) Str::ulid();
    event(new UserRegistered(userId: $id, brandId: $brand->getKey(), email: $email, displayName: $name, username: $username, locale: 'de', registeredAt: now()->toIso8601String()));

    return $id;
}

/** @param array<string, mixed> $attributes */
function regSearchRegistration(Brand $brand, array $attributes = [], ?RegistrationType $type = null, ?string $registrant = null): Registration
{
    app(BrandContext::class)->set($brand);
    $type ??= RegistrationType::factory()->create(['name' => 'Weekend pass']);

    return Registration::factory()->forType($type)->forRegistrant($registrant ?? (string) Str::ulid())->create($attributes);
}

/** @return array<string, mixed> */
function regSearchJson(object $user, string $query, array $session = []): array
{
    $json = test()->actingAs($user)->withSession($session)
        ->postJson('http://admin.console-admin.test/admin/search/results', searchRequestBody($query))
        ->assertOk()
        ->json();
    app()->forgetScopedInstances();

    return $json;
}

/** @return list<array<string, mixed>> */
function regSearchRows(array $answer, string $type): array
{
    foreach ($answer['groups'] as $group) {
        if ($group['type'] === $type) {
            return $group['results'];
        }
    }

    return [];
}

/** @return list<string> */
function regSearchTitles(array $answer, string $type): array
{
    return array_column(regSearchRows($answer, $type), 'title');
}

it('finds a registration by organization, billing recipient, billing e-mail and the registrant, and shows what the list shows', function (): void {
    [$admin, $a] = regSearchSetup();
    $mara = regSearchRegistrant($a, 'Mara Lindqvist', 'maralq', 'mara.l@example.test');
    $byRegistrant = regSearchRegistration($a, ['status' => RegistrationStatus::Confirmed, 'organization_name' => 'Orbit Crew'], registrant: $mara);
    $byOrganization = regSearchRegistration($a, ['organization_name' => 'Zanzibar Gaming eV'], registrant: regSearchRegistrant($a, 'Other One', 'other1', 'o1@example.test'));
    $byRecipient = regSearchRegistration($a, ['billing_recipient_name' => 'Quentin Quirrell'], registrant: regSearchRegistrant($a, 'Other Two', 'other2', 'o2@example.test'));
    $byBilling = regSearchRegistration($a, ['billing_email' => 'invoices@vortex.example'], registrant: regSearchRegistrant($a, 'Other Three', 'other3', 'o3@example.test'));

    foreach ([
        'lindqvist' => $byRegistrant,
        '@maralq' => $byRegistrant,
        'mara.l@example' => $byRegistrant,
        'zanzibar' => $byOrganization,
        'quirrell' => $byRecipient,
        'vortex.example' => $byBilling,
    ] as $term => $expected) {
        $ids = array_column(regSearchRows(regSearchJson($admin, 'q='.urlencode($term)), 'registration'), 'id');
        expect($ids)->toBe([$expected->getKey()], "term {$term}");
    }

    expect(regSearchRows(regSearchJson($admin, 'q=lindqvist'), 'registration')[0])->toMatchArray([
        'id' => $byRegistrant->getKey(),
        'title' => 'Mara Lindqvist',
        'subtitle' => 'mara.l@example.test · Orbit Crew',
        'snippet' => 'Weekend pass',
        'badge' => 'Confirmed',
        'badgeState' => 'ok',
        'url' => '/admin/registrations/'.$byRegistrant->getKey(),
        'personal' => true,
        'exact' => false,
    ]);
});

it('does not let a term that is only @ signs match every registrant with a username', function (): void {
    [$admin, $a] = regSearchSetup();
    $mara = regSearchRegistrant($a, 'Mara Lindqvist', 'maralq', 'mara.l@example.test');
    regSearchRegistration($a, ['organization_name' => 'Orbit Crew'], registrant: $mara);

    // "@@" without its @ is empty, and an empty pattern would be "%%".
    foreach (['@@', '@@@'] as $term) {
        expect(regSearchRows(regSearchJson($admin, 'q='.urlencode($term)), 'registration'))->toBe([], "term {$term}");
    }

    expect(array_column(regSearchRows(regSearchJson($admin, 'q='.urlencode('@maralq')), 'registration'), 'title'))->toBe(['Mara Lindqvist']);
});

it('hides abandoned checkouts exactly as the list does', function (): void {
    [$admin, $a] = regSearchSetup();
    regSearchRegistration($a, ['organization_name' => 'Ghost Cart Crew', 'cart_hold_expires_at' => now()->subDay(), 'status' => RegistrationStatus::Submitted]);

    $list = test()->actingAs($admin)->get('http://admin.console-admin.test/admin/registrations?search=ghost')->assertOk();
    $listed = count($list->viewData('page')['props']['registrations']['data'] ?? []);
    app()->forgetScopedInstances();

    expect(count(regSearchRows(regSearchJson($admin, 'q=ghost'), 'registration')))->toBe($listed);
});

it('opens a registration page for the person who found it', function (): void {
    [$admin, $a] = regSearchSetup();
    regSearchRegistration($a, ['organization_name' => 'Openable Org']);

    $row = regSearchRows(regSearchJson($admin, 'q=openable'), 'registration')[0];

    test()->actingAs($admin)->get('http://admin.console-admin.test'.$row['url'])->assertOk();
});

it('marks a pasted registration id as an exact hit', function (): void {
    [$admin, $a] = regSearchSetup();
    $registration = regSearchRegistration($a);
    regSearchRegistration($a);

    $rows = regSearchRows(regSearchJson($admin, 'q='.strtoupper($registration->getKey())), 'registration');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['id'])->toBe($registration->getKey())
        ->and($rows[0]['exact'])->toBeTrue();
});

it('treats % and _ in the term as themselves', function (): void {
    [$admin, $a] = regSearchSetup();
    regSearchRegistration($a, ['organization_name' => 'Snake_case Org']);
    regSearchRegistration($a, ['organization_name' => 'Snakexcase Org']);
    regSearchRegistration($a, ['organization_name' => '100% Org']);
    regSearchRegistration($a, ['organization_name' => '100 Org']);
    app(BrandContext::class)->set($a);
    RegistrationType::factory()->create(['name' => 'Type_one']);
    RegistrationType::factory()->create(['name' => 'Typexone']);
    Quota::factory()->create(['name' => 'Quota_a']);
    Quota::factory()->create(['name' => 'Quotaxa']);
    EntryCondition::factory()->create(['name' => 'Cond_a', 'key' => 'cond-a-1']);
    EntryCondition::factory()->create(['name' => 'Condxa', 'key' => 'cond-a-2']);

    expect(array_column(regSearchRows(regSearchJson($admin, 'q='.urlencode('e_c')), 'registration'), 'subtitle'))->toBe(['Snake_case Org'])
        ->and(array_column(regSearchRows(regSearchJson($admin, 'q='.urlencode('0%')), 'registration'), 'subtitle'))->toBe(['100% Org'])
        ->and(regSearchTitles(regSearchJson($admin, 'q='.urlencode('e_o')), 'registration-type'))->toBe(['Type_one'])
        ->and(regSearchTitles(regSearchJson($admin, 'q='.urlencode('a_a')), 'quota'))->toBe(['Quota_a'])
        ->and(regSearchTitles(regSearchJson($admin, 'q='.urlencode('d_a')), 'entry-condition'))->toBe(['Cond_a']);
});

it('gives a person without the list capability no group and no error', function (): void {
    [$admin, $a] = regSearchSetup(['platform.access-admin']);
    regSearchRegistration($a, ['organization_name' => 'Hidden Crew']);
    app(BrandContext::class)->set($a);
    Quota::factory()->create(['name' => 'Hidden quota']);

    $answer = regSearchJson($admin, 'q=hidden');

    expect($answer['groups'])->toBe([])
        ->and($answer['incomplete'])->toBeFalse()
        ->and(DB::table('audit_log_entries')->where('action', 'platform.console-search')->count())->toBe(0);
});

it('gives each list its own capability: quotas only for manage-quotas, registrations only for view-registrations', function (): void {
    [$admin, $a] = regSearchSetup(['platform.access-admin', 'registration.manage-quotas']);
    regSearchRegistration($a, ['organization_name' => 'Shared Word Org']);
    app(BrandContext::class)->set($a);
    Quota::factory()->create(['name' => 'Shared Word quota']);

    $answer = regSearchJson($admin, 'q='.urlencode('shared word'));

    expect(array_column($answer['groups'], 'type'))->toBe(['quota']);
});

it('stays inside the person\'s brand, also when another brand holds the identical name', function (): void {
    [, $a, $b] = regSearchSetup();
    $user = brandConsoleUser($a, REG_SEARCH_VIEW);
    $own = regSearchRegistration($a, ['organization_name' => 'Twin Crew']);
    regSearchRegistration($b, ['organization_name' => 'Twin Crew']);
    app(BrandContext::class)->set($a);
    $ownType = RegistrationType::factory()->create(['name' => 'Twin type']);
    $ownQuota = Quota::factory()->create(['name' => 'Twin quota']);
    $ownCondition = EntryCondition::factory()->create(['name' => 'Twin condition']);
    app(BrandContext::class)->set($b);
    RegistrationType::factory()->create(['name' => 'Twin type']);
    Quota::factory()->create(['name' => 'Twin quota']);
    EntryCondition::factory()->create(['name' => 'Twin condition']);

    $answer = regSearchJson($user, 'q=twin', [ConsoleSelection::SESSION_BRAND => $a->getKey()]);

    expect(array_column(regSearchRows($answer, 'registration'), 'id'))->toBe([$own->getKey()])
        ->and(array_column(regSearchRows($answer, 'registration-type'), 'id'))->toBe([$ownType->getKey()])
        ->and(array_column(regSearchRows($answer, 'quota'), 'id'))->toBe([$ownQuota->getKey()])
        ->and(array_column(regSearchRows($answer, 'entry-condition'), 'id'))->toBe([$ownCondition->getKey()]);
});

it('narrows an operator-level person to the picked brand and event, and keeps brand-wide rows', function (): void {
    [$admin, $a, $b] = regSearchSetup();
    $eventOne = (string) Str::ulid();
    $eventTwo = (string) Str::ulid();
    app(BrandContext::class)->set($a);
    $typeOne = RegistrationType::factory()->create(['name' => 'Pick pass one', 'event_id' => $eventOne]);
    $typeTwo = RegistrationType::factory()->create(['name' => 'Pick pass two', 'event_id' => $eventTwo]);
    $generalCondition = EntryCondition::factory()->create(['name' => 'Pick condition general', 'event_id' => null]);
    $oneCondition = EntryCondition::factory()->create(['name' => 'Pick condition one', 'event_id' => $eventOne]);
    EntryCondition::factory()->create(['name' => 'Pick condition two', 'event_id' => $eventTwo]);
    $quota = Quota::factory()->create(['name' => 'Pick quota']);
    $regOne = regSearchRegistration($a, ['organization_name' => 'Pick org one'], $typeOne);
    regSearchRegistration($a, ['organization_name' => 'Pick org two'], $typeTwo);
    regSearchRegistration($b, ['organization_name' => 'Pick org other brand']);

    $all = regSearchJson($admin, 'q=pick');
    expect(regSearchRows($all, 'registration'))->toHaveCount(3);

    $event = regSearchJson($admin, 'q=pick&scope=event', [ConsoleSelection::SESSION_BRAND => $a->getKey(), ConsoleSelection::SESSION_EVENT => $eventOne]);

    expect(array_column(regSearchRows($event, 'registration'), 'id'))->toBe([$regOne->getKey()])
        ->and(array_column(regSearchRows($event, 'registration-type'), 'id'))->toBe([$typeOne->getKey()])
        ->and(array_column(regSearchRows($event, 'entry-condition'), 'id'))->toEqualCanonicalizing([$generalCondition->getKey(), $oneCondition->getKey()])
        ->and(array_column(regSearchRows($event, 'quota'), 'id'))->toBe([$quota->getKey()]);
});

it('shows types, quotas and entry conditions as their lists do and opens them', function (): void {
    [$admin, $a] = regSearchSetup();
    app(BrandContext::class)->set($a);
    $type = RegistrationType::factory()->create(['name' => 'Showcase pass']);
    Registration::factory()->forType($type)->create();
    Registration::factory()->forType($type)->create();
    $quota = Quota::factory()->create(['name' => 'Showcase quota', 'capacity' => 40, 'consumed' => 7]);
    $quota->registrationTypes()->attach($type->getKey());
    $condition = EntryCondition::factory()->create(['name' => 'Showcase proof', 'key' => 'showcase-proof']);

    $answer = regSearchJson($admin, 'q=showcase');

    expect(regSearchRows($answer, 'registration-type')[0])->toMatchArray([
        'title' => 'Showcase pass',
        'url' => '/admin/registration-types/'.$type->getKey().'/edit',
        'snippet' => '2 registrations',
        'personal' => false,
    ])
        ->and(regSearchRows($answer, 'quota')[0])->toMatchArray([
            'title' => 'Showcase quota',
            'subtitle' => '7 / 40',
            'snippet' => 'Showcase pass',
            'personal' => false,
        ])
        ->and(regSearchRows($answer, 'entry-condition')[0])->toMatchArray([
            'title' => 'Showcase proof',
            'subtitle' => 'showcase-proof',
            'url' => '/admin/entry-conditions/'.$condition->getKey().'/edit',
            'personal' => false,
        ]);

    foreach (['registration-type', 'quota', 'entry-condition'] as $kind) {
        test()->actingAs($admin)->get('http://admin.console-admin.test'.regSearchRows($answer, $kind)[0]['url'])->assertOk();
    }
});

it('marks an exact key or id of a condition, type and quota', function (): void {
    [$admin, $a] = regSearchSetup();
    app(BrandContext::class)->set($a);
    $condition = EntryCondition::factory()->create(['name' => 'Exact cond', 'key' => 'exact-key']);
    $quota = Quota::factory()->create(['name' => 'Exact quota']);

    expect(regSearchRows(regSearchJson($admin, 'q=exact-key'), 'entry-condition')[0]['exact'])->toBeTrue()
        ->and(regSearchRows(regSearchJson($admin, 'q='.$quota->getKey()), 'quota')[0]['exact'])->toBeTrue()
        ->and(regSearchRows(regSearchJson($admin, 'q='.$condition->getKey()), 'entry-condition')[0]['exact'])->toBeTrue();
});

it('audits a search that returned registrations as personal, and one that returned only quotas as not', function (): void {
    [$admin, $a] = regSearchSetup();
    regSearchRegistration($a, ['organization_name' => 'Audited Crew']);
    app(BrandContext::class)->set($a);
    Quota::factory()->create(['name' => 'Plain quota']);

    regSearchJson($admin, 'q=plain+quota');
    expect(DB::table('audit_log_entries')->where('action', 'platform.console-search')->count())->toBe(0);

    regSearchJson($admin, 'q=audited');
    expect(DB::table('audit_log_entries')->where('action', 'platform.console-search')->count())->toBe(1);
});

it('runs the same number of queries for one hit and for many, and honours the limit', function (): void {
    [$admin, $a] = regSearchSetup();
    $count = function () use ($admin): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        regSearchJson($admin, 'q=bulk');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $type = null;
    app(BrandContext::class)->set($a);
    $type = RegistrationType::factory()->create(['name' => 'Bulk pass']);
    Quota::factory()->create(['name' => 'Bulk quota']);
    EntryCondition::factory()->create(['name' => 'Bulk condition']);
    regSearchRegistration($a, ['organization_name' => 'Bulk 0'], $type, regSearchRegistrant($a, 'Bulk Person 0', 'bulk0', 'bulk0@example.test'));
    // The first request warms the permission and role caches, which only it pays for.
    $count();
    $one = $count();

    for ($i = 1; $i <= 5; $i++) {
        app(BrandContext::class)->set($a);
        RegistrationType::factory()->create(['name' => "Bulk pass {$i}"]);
        Quota::factory()->create(['name' => "Bulk quota {$i}"]);
        EntryCondition::factory()->create(['name' => "Bulk condition {$i}"]);
        regSearchRegistration($a, ['organization_name' => "Bulk {$i}"], $type, regSearchRegistrant($a, "Bulk Person {$i}", "bulk{$i}", "bulk{$i}@example.test"));
    }

    expect($count())->toBe($one)
        ->and(regSearchRows(regSearchJson($admin, 'q=bulk&limit=2'), 'registration'))->toHaveCount(2)
        ->and(regSearchRows(regSearchJson($admin, 'q=bulk&limit=2'), 'quota'))->toHaveCount(2);
});
