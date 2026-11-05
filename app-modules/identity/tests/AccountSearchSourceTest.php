<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * Accounts in the console search (#677, D-SRC-06): name, username and e-mail
 * through `AccountsInScopeQuery`, so a hit is an account the person's console
 * can open (ADR-0016), shown as the Users list shows it, and audited as a
 * search that returned personal data (D-SRC-07).
 */
function accountSearchHost(): string
{
    return 'admin.console-admin.test';
}

/**
 * @param  list<string>  $permissions
 * @return array{0: Operator, 1: User, 2: Brand, 3: Brand}
 */
function accountSearchSetup(array $permissions = ['platform.access-admin', 'identity.view-users']): array
{
    [$operator, $admin] = identityConsoleAdmin($permissions);
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'acc-search-a', 'name' => 'Alpha']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'acc-search-b', 'name' => 'Beta']);

    return [$operator, $admin, $a, $b];
}

function accountSearchMember(Brand $brand, array $attributes = []): User
{
    app(BrandContext::class)->set($brand);
    $user = User::factory()->create($attributes);
    BrandMembership::factory()->create(['user_id' => $user->getKey()]);

    return $user;
}

/** @return array<string, mixed> */
function accountSearchJson(object $user, string $query, array $session = []): array
{
    $json = test()->actingAs($user)->withSession($session)
        ->getJson('http://'.accountSearchHost().'/admin/search/results?'.$query)
        ->assertOk()
        ->json();
    app()->forgetScopedInstances();

    return $json;
}

/** @return list<string> */
function accountSearchNames(array $answer): array
{
    foreach ($answer['groups'] as $group) {
        if ($group['type'] === 'account') {
            return array_column($group['results'], 'title');
        }
    }

    return [];
}

it('finds an account by name, username and e-mail, and shows what the Users list shows', function (): void {
    [, $admin, $a] = accountSearchSetup();
    $mara = accountSearchMember($a, ['name' => 'Mara Lindqvist', 'username' => 'maralq', 'email' => 'mara.l@example.test']);
    $mara->forceFill(['email_verified_at' => null])->save();

    foreach (['lindqvist', 'maralq', '@maralq', 'mara.l@example'] as $term) {
        $answer = accountSearchJson($admin, 'q='.urlencode($term));
        expect(accountSearchNames($answer))->toBe(['Mara Lindqvist']);
    }

    $row = accountSearchJson($admin, 'q=lindqvist')['groups'][0]['results'][0];

    expect($row)->toMatchArray([
        'id' => $mara->getKey(),
        'type' => 'account',
        'title' => 'Mara Lindqvist',
        'subtitle' => 'mara.l@example.test · unverified',
        'badge' => 'Active',
        'badgeState' => 'ok',
        'url' => '/admin/users/'.$mara->getKey().'/edit',
        'personal' => true,
    ]);
});

it('treats % and _ in the term as themselves', function (): void {
    [, $admin, $a] = accountSearchSetup();
    accountSearchMember($a, ['name' => 'Snake_case Person', 'username' => 'snakecase', 'email' => 'snake1@example.test']);
    accountSearchMember($a, ['name' => 'Snakexcase Person', 'username' => 'snakexcase', 'email' => 'snake2@example.test']);
    accountSearchMember($a, ['name' => '100% Person', 'username' => 'hundred', 'email' => 'hundred@example.test']);
    accountSearchMember($a, ['name' => '100 Person', 'username' => 'hundred2', 'email' => 'hundred2@example.test']);

    expect(accountSearchNames(accountSearchJson($admin, 'q='.urlencode('e_c'))))->toBe(['Snake_case Person'])
        ->and(accountSearchNames(accountSearchJson($admin, 'q='.urlencode('0%'))))->toBe(['100% Person']);
});

it('offers an operator-level person their operator\'s accounts and never an account known only to another operator', function (): void {
    [, $admin, $a] = accountSearchSetup();
    $foreignBrand = Brand::factory()->create(['slug' => 'acc-search-foreign', 'operator_id' => Operator::factory()]);
    accountSearchMember($a, ['name' => 'Ours Person', 'email' => 'ours@example.test']);
    accountSearchMember($foreignBrand, ['name' => 'Foreign Person', 'email' => 'foreign@example.test']);
    // Registered but tied to nobody yet: reachable, as on the account page.
    User::factory()->create(['name' => 'Untied Person', 'email' => 'untied@example.test']);

    $names = accountSearchNames(accountSearchJson($admin, 'q=person'));

    expect($names)->toContain('Ours Person', 'Untied Person')
        ->and($names)->not->toContain('Foreign Person');
});

it('shows a brand-level person with roles on two brands only the accounts of the active brand', function (): void {
    [, , $a, $b] = accountSearchSetup();
    $user = brandConsoleUser($a, ['platform.access-admin', 'identity.view-users']);
    brandConsoleUser($b, ['platform.access-admin', 'identity.view-users'], $user);
    accountSearchMember($a, ['name' => 'Alpha Person', 'email' => 'alpha@example.test']);
    accountSearchMember($b, ['name' => 'Beta Person', 'email' => 'beta@example.test']);

    expect(accountSearchNames(accountSearchJson($user, 'q=person', [ConsoleSelection::SESSION_BRAND => $a->getKey()])))->toBe(['Alpha Person'])
        ->and(accountSearchNames(accountSearchJson($user, 'q=person', [ConsoleSelection::SESSION_BRAND => $b->getKey()])))->toBe(['Beta Person']);
});

it('narrows an operator-level person to the accounts of the picked brand, like the list\'s brand filter', function (): void {
    [, $admin, $a, $b] = accountSearchSetup();
    accountSearchMember($a, ['name' => 'Alpha Person', 'email' => 'alpha@example.test']);
    accountSearchMember($b, ['name' => 'Beta Person', 'email' => 'beta@example.test']);

    $names = accountSearchNames(accountSearchJson($admin, 'q=person&scope=brand', [ConsoleSelection::SESSION_BRAND => $a->getKey()]));

    expect($names)->toBe(['Alpha Person']);
});

it('gives a person without the capability no group and no error', function (): void {
    [, $admin, $a] = accountSearchSetup(['platform.access-admin']);
    accountSearchMember($a, ['name' => 'Hidden Person', 'email' => 'hidden@example.test']);

    $answer = accountSearchJson($admin, 'q=hidden');

    expect($answer['groups'])->toBe([])
        ->and($answer['incomplete'])->toBeFalse()
        ->and(DB::table('audit_log_entries')->where('action', 'platform.console-search')->count())->toBe(0);
});

it('links to an account page the person can open', function (): void {
    [, $admin, $a] = accountSearchSetup(['platform.access-admin', 'identity.view-users', 'identity.update-users']);
    accountSearchMember($a, ['name' => 'Open Person', 'email' => 'open@example.test']);

    $row = accountSearchJson($admin, 'q=open+person')['groups'][0]['results'][0];

    test()->actingAs($admin)->get('http://'.accountSearchHost().$row['url'])->assertOk();
});

it('audits a search that returned accounts, without the term, and nothing for a search that found none', function (): void {
    [, $admin, $a] = accountSearchSetup();
    accountSearchMember($a, ['name' => 'Quokka Person', 'email' => 'quokka@example.test']);

    accountSearchJson($admin, 'q=nothingmatchesthis');
    expect(DB::table('audit_log_entries')->where('action', 'platform.console-search')->count())->toBe(0);

    accountSearchJson($admin, 'q=quokka');

    $entries = DB::table('audit_log_entries')->where('action', 'platform.console-search')->get();
    expect($entries)->toHaveCount(1)
        ->and($entries->first()->actor_user_id)->toBe((string) $admin->getKey())
        ->and(json_decode((string) $entries->first()->context, true))->toMatchArray(['result_count' => 1, 'personal_count' => 1])
        ->and(json_encode(DB::table('audit_log_entries')->get()))->not->toContain('quokka');
});

it('labels a locked account as the list does', function (): void {
    [, $admin, $a] = accountSearchSetup();
    accountSearchMember($a, ['name' => 'Locked Person', 'email' => 'locked@example.test', 'state' => AccountState::Locked]);

    $row = accountSearchJson($admin, 'q=locked+person')['groups'][0]['results'][0];

    expect($row['badge'])->toBe('Account locked')->and($row['badgeState'])->toBe('danger');
});
