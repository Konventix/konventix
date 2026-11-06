<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Identity\Queries\AccountsInScopeQuery;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchPass;
use Konventix\Platform\Search\SearchRegistry;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;
use Konventix\Platform\Search\SearchSourceFailure;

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
    // The admin is searchable too, so nothing random may stay on it: a generated
    // address once matched "mara" and failed a list comparison.
    $admin->forceFill(['name' => 'Console Operator', 'email' => 'console-operator@acc-search.test', 'username' => 'console-operator'])->save();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'acc-search-a', 'name' => 'Alpha']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'acc-search-b', 'name' => 'Beta']);

    return [$operator, $admin, $a, $b];
}

function accountSearchMember(Brand $brand, array $attributes = []): User
{
    app(BrandContext::class)->set($brand);
    $serial = fake()->unique()->numerify('#######');
    $user = User::factory()->create([...['email' => "m{$serial}@acc-search.test", 'username' => "m{$serial}"], ...$attributes]);
    BrandMembership::factory()->create(['user_id' => $user->getKey()]);

    return $user;
}

/** @return array<string, mixed> */
function accountSearchJson(object $user, string $query, array $session = []): array
{
    $json = test()->actingAs($user)->withSession($session)
        ->postJson('http://'.accountSearchHost().'/admin/search/results', searchRequestBody($query))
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
    [, $admin, $a] = accountSearchSetup();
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

// Typo tolerance and accent-insensitive matching (#677, D-SRC-05): fuzzy is a
// fallback that runs only when the plain pass found nothing, for a term of five
// characters or more, and never on ids, numbers or addresses.
it('finds "Lindqvist" by "lindkvist", "Müller" by "muller", "Weiß" by "weiss", and a part of a word', function (): void {
    [, $admin, $a] = accountSearchSetup();
    accountSearchMember($a, ['name' => 'Mara Lindqvist']);
    accountSearchMember($a, ['name' => 'Hans Müller']);
    accountSearchMember($a, ['name' => 'Eva Weiß']);
    accountSearchMember($a, ['name' => 'Tom Kowalski']);

    // Random factory addresses may hold a "muller" too: the accent test is that the name is among the hits.
    expect(accountSearchNames(accountSearchJson($admin, 'q=lindkvist')))->toBe(['Mara Lindqvist'])
        ->and(accountSearchNames(accountSearchJson($admin, 'q=muller')))->toContain('Hans Müller')
        ->and(accountSearchNames(accountSearchJson($admin, 'q=MÜLLER')))->toContain('Hans Müller')
        ->and(accountSearchNames(accountSearchJson($admin, 'q=weiss')))->toContain('Eva Weiß')
        ->and(accountSearchNames(accountSearchJson($admin, 'q=weiß')))->toContain('Eva Weiß')
        ->and(accountSearchNames(accountSearchJson($admin, 'q=ndqv')))->toBe(['Mara Lindqvist'])
        ->and(accountSearchNames(accountSearchJson($admin, 'q=kowalsky')))->toBe(['Tom Kowalski']);
});

it('does not let a short or a plainly matched term pull in similar people', function (): void {
    [, $admin, $a] = accountSearchSetup();
    foreach (['Mara Lindqvist', 'Maria Costa', 'Marc Odin', 'Mira Voss', 'Marek Stein'] as $name) {
        accountSearchMember($a, ['name' => $name]);
    }

    // "mara" is found plainly: nothing merely similar joins it.
    expect(accountSearchNames(accountSearchJson($admin, 'q=mara')))->toBe(['Mara Lindqvist'])
        // Four characters with no plain hit stay empty: too close to too many names.
        ->and(accountSearchNames(accountSearchJson($admin, 'q=marx')))->toBe([])
        // Five or more with no plain hit may be a typo: the nearest name, not every "Mar…".
        ->and(accountSearchNames(accountSearchJson($admin, 'q=lindqvst')))->toBe(['Mara Lindqvist']);
});

it('puts exact before prefix before contains before fuzzy', function (): void {
    [, , $a] = accountSearchSetup();
    foreach (['Mara Lindkvist', 'Zed Mara Lindqvist', 'Lindqvist Berg', 'Lindqvist'] as $name) {
        accountSearchMember($a, ['name' => $name]);
    }
    DB::select("select set_config('pg_trgm.word_similarity_threshold', '0.5', true)");

    [$plain] = SearchPass::run(false, fn () => User::query()->where(fn ($q) => LikeTerm::addMatches($q, 'lindqvist', ['name']))->pluck('name')->all());
    [$names] = SearchPass::run(true, fn () => LikeTerm::containsOrKey(User::query(), 'lindqvist', ['name'])->orderBy('name')->pluck('name')->all());

    expect($plain)->toHaveCount(3)
        ->and($names)->toBe(['Lindqvist', 'Lindqvist Berg', 'Zed Mara Lindqvist', 'Mara Lindkvist']);
});

it('ranks the plain hits of a search the same way', function (): void {
    [, $admin, $a] = accountSearchSetup();
    // A word random factory data can't contain: "mara" once matched a generated address.
    foreach (['Aqwixl Zed', 'Qwixl Quill', 'Qwixl'] as $name) {
        accountSearchMember($a, ['name' => $name]);
    }

    expect(accountSearchNames(accountSearchJson($admin, 'q=qwixl')))->toBe(['Qwixl', 'Qwixl Quill', 'Aqwixl Zed']);
});

it('never goes fuzzy on an id, an e-mail address or a number', function (): void {
    [, $admin, $a] = accountSearchSetup();
    $user = accountSearchMember($a, ['name' => 'Anna Schmidt', 'email' => 'anna.schmidt@example.test', 'username' => 'annaschmidt']);

    $id = (string) $user->getKey();
    $nearId = substr($id, 0, -1).($id[-1] === '0' ? '1' : '0');

    expect(accountSearchNames(accountSearchJson($admin, 'q='.$id)))->toBe(['Anna Schmidt'])
        ->and(accountSearchNames(accountSearchJson($admin, 'q='.$nearId)))->toBe([])
        ->and(accountSearchNames(accountSearchJson($admin, 'q='.urlencode('anna.schmitd@example.test'))))->toBe([])
        ->and(accountSearchNames(accountSearchJson($admin, 'q=annaschmitd')))->toBe([]);
});

it('treats %, _, quotes and full-text operators as plain characters, without an error', function (): void {
    [, $admin, $a] = accountSearchSetup();
    $percent = accountSearchMember($a, ['name' => 'Pat 100% Off']);
    accountSearchMember($a, ['name' => 'Pat 1000 Off']);
    $under = accountSearchMember($a, ['name' => 'Kim a_b Lee']);
    accountSearchMember($a, ['name' => 'Kim aXb Lee']);

    expect(accountSearchNames(accountSearchJson($admin, 'q='.urlencode('100%'))))->toBe(['Pat 100% Off'])
        ->and(accountSearchNames(accountSearchJson($admin, 'q='.urlencode('a_b'))))->toBe(['Kim a_b Lee']);

    foreach (['%', '_', '"', "'", '\\', "' or 1=1 --", 'foo & bar', 'foo | !bar', '(foo', ':*', '<->', '"unterminated phrase', 'a:b', '@', '%%%%%%', str_repeat('x', 300)] as $term) {
        $answer = accountSearchJson($admin, 'q='.urlencode($term));

        expect($answer['incomplete'])->toBeFalse("term {$term}");
    }

    expect([$percent, $under])->toHaveCount(2);
});

it('runs the same number of queries for one fuzzy hit and for many', function (): void {
    [, $admin, $a] = accountSearchSetup();
    accountSearchMember($a, ['name' => 'Mara Lindqvist']);

    $count = function () use ($admin): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        accountSearchJson($admin, 'q=lindkvist');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $count();
    $one = $count();

    foreach (range(1, 8) as $i) {
        accountSearchMember($a, ['name' => "Person{$i} Lindqvist"]);
    }

    expect($count())->toBe($one);
});

it('audits a fuzzy search that returned accounts, and the term is nowhere in the entry', function (): void {
    [, $admin, $a] = accountSearchSetup();
    accountSearchMember($a, ['name' => 'Mara Lindqvist']);

    accountSearchJson($admin, 'q=lindkvist');

    $entries = DB::table('audit_log_entries')->where('action', 'platform.console-search')->get();
    expect($entries)->toHaveCount(1)
        ->and(json_decode((string) $entries->first()->context, true))->toMatchArray(['result_count' => 1, 'personal_count' => 1])
        ->and(json_encode(DB::table('audit_log_entries')->get()))->not->toContain('lindkvist');
});

it('loses only the slow source, not the search, when one runs past the statement timeout', function (): void {
    config(['platform.search.statement_timeout_ms' => 100]);
    [, $admin, $a] = accountSearchSetup();
    accountSearchMember($a, ['name' => 'Mara Lindqvist']);

    app(SearchRegistry::class)->add(new class implements SearchSource
    {
        public function module(): string
        {
            return 'identity';
        }

        public function type(): string
        {
            return 'slow-fixture';
        }

        public function query(): string
        {
            return AccountsInScopeQuery::class;
        }

        public function results(Actor $actor, SearchRequest $request): array
        {
            DB::select('select pg_sleep(2)');

            return [new SearchResult('1', 'slow-fixture', 'Slow', 'never', '/never')];
        }
    });
    Exceptions::fake();

    $answer = accountSearchJson($admin, 'q=lindqvist');

    expect($answer['incomplete'])->toBeTrue()
        ->and(array_column($answer['groups'], 'type'))->toBe(['account'])
        ->and(accountSearchNames($answer))->toBe(['Mara Lindqvist']);
    Exceptions::assertReported(SearchSourceFailure::class);

    // The settings were put back, nothing leaks into the rest of the transaction.
    expect(DB::selectOne("select current_setting('statement_timeout') as t")->t)->not->toBe('100ms');
});
