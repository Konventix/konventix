<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Konventix\Platform\Http\Middleware\NoStoreResponses;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchPass;
use Konventix\Platform\Search\SearchRegistry;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSourceFailure;
use Konventix\Platform\Tests\Fixtures\Search\FixedSearchSource;
use Konventix\Platform\Tests\Fixtures\Search\ThrowingSearchSource;
use Spatie\Permission\PermissionRegistrar;

/**
 * The console search (#677, ADR-0099, D-SRC-03 … 08): who is asked, which brands
 * they reach, what a failing source costs, and what the audit trail keeps. The
 * real sources have their own tests beside their modules.
 */
const CONSOLE_SEARCH_HOST = 'admin.search.test';

/**
 * The instance's operator on the search test host, with two brands.
 *
 * @return array{0: Operator, 1: Brand, 2: Brand}
 */
function consoleSearchOperator(): array
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => CONSOLE_SEARCH_HOST])->save();

    return [
        $operator,
        Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'search-a', 'name' => 'Alpha']),
        Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'search-b', 'name' => 'Beta']),
    ];
}

/**
 * One search request as the palette sends it, followed by the request boundary
 * Octane gives between two (`forgetScopedInstances`, .ai/rules/tests.md).
 *
 * @param  array<string, mixed>  $session
 * @return array<string, mixed>
 */
function consoleSearchJson(object $user, string $query, array $session = []): array
{
    $json = test()->actingAs($user)->withSession($session)
        ->postJson('http://'.CONSOLE_SEARCH_HOST.'/admin/search/results', searchRequestBody($query))
        ->assertOk()
        ->json();
    app()->forgetScopedInstances();

    return $json;
}

/** @return list<string> */
function consoleSearchTypes(array $answer): array
{
    return array_column($answer['groups'], 'type');
}

it('gives a person without the capability no group and no error, and a removed role takes effect on the next search', function (): void {
    $source = new FixedSearchSource;
    app(SearchRegistry::class)->add($source);
    [$operator] = consoleSearchOperator();
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);
    [, $outsider] = dashboardConsoleOperator([], CONSOLE_SEARCH_HOST);

    expect(consoleSearchTypes(consoleSearchJson($outsider, 'q=zebra')))->toBe([])
        ->and($source->requests)->toBe([]);

    $answer = consoleSearchJson($reader, 'q=zebra');
    expect(consoleSearchTypes($answer))->toBe(['fixture'])
        ->and($answer['incomplete'])->toBeFalse();

    // Take the role away: nothing is cached, the next search shows nothing.
    DB::table((string) config('permission.table_names.model_has_roles'))
        ->where('model_id', $reader->getKey())
        ->where('model_type', $reader->getMorphClass())
        ->delete();
    $reader->forgetCachedPermissions();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $count = count($source->requests);

    test()->actingAs($reader)->postJson('http://'.CONSOLE_SEARCH_HOST.'/admin/search/results', searchRequestBody('q=zebra'))->assertForbidden();
    expect($source->requests)->toHaveCount($count);
});

it('lets a brand-level person with roles on two brands search only the active brand', function (): void {
    $source = new FixedSearchSource;
    app(SearchRegistry::class)->add($source);
    [, $a, $b] = consoleSearchOperator();
    $user = brandConsoleUser($a, ['platform.access-admin', 'platform.view-diagnostics']);
    brandConsoleUser($b, ['platform.access-admin', 'platform.view-diagnostics'], $user);

    consoleSearchJson($user, 'q=zebra', [ConsoleSelection::SESSION_BRAND => $a->getKey()]);
    expect($source->requests[0]->brandIds)->toBe([$a->getKey()]);

    consoleSearchJson($user, 'q=zebra&scope=all', [ConsoleSelection::SESSION_BRAND => $b->getKey()]);
    expect($source->requests[1]->brandIds)->toBe([$b->getKey()]);
});

it('lets an operator-level person search every brand of their operator and nobody else\'s', function (): void {
    $source = new FixedSearchSource;
    app(SearchRegistry::class)->add($source);
    [$operator, $a, $b] = consoleSearchOperator();
    $foreign = Brand::factory()->create(['slug' => 'search-foreign', 'operator_id' => Operator::factory()]);
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);

    $answer = consoleSearchJson($reader, 'q=zebra');

    $seen = $source->requests[0]->brandIds;
    expect($seen)->toContain($a->getKey(), $b->getKey())
        ->and($seen)->not->toContain($foreign->getKey())
        ->and($answer['scope'])->toBe('all');
});

it('only narrows with the scope choice and falls back when there is nothing to narrow to', function (): void {
    $source = new FixedSearchSource;
    app(SearchRegistry::class)->add($source);
    [, $a, $b] = consoleSearchOperator();
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);

    // A brand pick narrows to it; an event pick narrows further.
    $answer = consoleSearchJson($reader, 'q=zebra&scope=brand', [ConsoleSelection::SESSION_BRAND => $a->getKey()]);
    expect($source->requests[0]->brandIds)->toBe([$a->getKey()])
        ->and($source->requests[0]->eventId)->toBeNull()
        ->and($answer['scope'])->toBe('brand');

    $answer = consoleSearchJson($reader, 'q=zebra&scope=event', [ConsoleSelection::SESSION_BRAND => $a->getKey(), ConsoleSelection::SESSION_EVENT => '01event']);
    expect($source->requests[1]->brandIds)->toBe([$a->getKey()])
        ->and($source->requests[1]->eventId)->toBe('01event')
        ->and($answer['scope'])->toBe('event');

    // Nothing picked: the widest scope the person has, and the answer says so.
    $this->flushSession();
    $answer = consoleSearchJson($reader, 'q=zebra&scope=event');
    expect($source->requests[2]->brandIds)->toContain($a->getKey(), $b->getKey())
        ->and($answer['scope'])->toBe('all');

    $this->flushSession();
    // A brand picked in the session that is not the person's to reach never widens anything.
    $foreign = Brand::factory()->create(['slug' => 'search-foreign2', 'operator_id' => Operator::factory()]);
    consoleSearchJson($reader, 'q=zebra&scope=brand', [ConsoleSelection::SESSION_BRAND => $foreign->getKey()]);
    expect($source->requests[3]->brandIds)->not->toContain($foreign->getKey());
});

it('gives a module switched off for a brand no hits from that brand', function (): void {
    $source = new FixedSearchSource(type: 'gallery-thing', module: 'gallery');
    app(SearchRegistry::class)->add($source);
    [, $a, $b] = consoleSearchOperator();
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);

    // Off everywhere: the source is never asked.
    consoleSearchJson($reader, 'q=zebra');
    expect($source->requests)->toBe([]);

    $this->activateModule('gallery', $a);
    app()->forgetScopedInstances();
    $answer = consoleSearchJson($reader, 'q=zebra');

    expect($source->requests)->toHaveCount(1)
        ->and($source->requests[0]->brandIds)->toBe([$a->getKey()])
        ->and($source->requests[0]->brandIds)->not->toContain($b->getKey())
        ->and(consoleSearchTypes($answer))->toBe(['gallery-thing']);
});

it('loses only the group of a source that throws, reports it and marks the answer incomplete', function (): void {
    Exceptions::fake();
    $registry = app(SearchRegistry::class);
    $registry->add(new ThrowingSearchSource);
    $registry->add(new FixedSearchSource(type: 'kept'));
    consoleSearchOperator();
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);

    $answer = consoleSearchJson($reader, 'q=zebra');

    expect(consoleSearchTypes($answer))->toBe(['kept'])
        ->and($answer['incomplete'])->toBeTrue();
    Exceptions::assertReported(fn (SearchSourceFailure $e): bool => $e->getMessage() === 'Search source "broken" failed: RuntimeException');
});

it('never writes the typed term to the log or to a reporter when a source times out or throws (D-SRC-07)', function (): void {
    config(['platform.search.statement_timeout_ms' => 150]);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        // Everything a log line or a reporter could print: message, context and
        // the exception with its chain and trace.
        $logged[] = $event->message.' '.json_encode(array_map(
            static fn (mixed $value): mixed => $value instanceof Throwable ? (string) $value : $value,
            $event->context,
        ), JSON_PARTIAL_OUTPUT_ON_ERROR);
    });
    $registry = app(SearchRegistry::class);
    $registry->add(new FixedSearchSource('slow', rows: function (SearchRequest $request): array {
        DB::select('select pg_sleep(1) where ?::text is not null', [$request->term]);

        return [];
    }));
    $registry->add(new FixedSearchSource('leaky', rows: static fn (SearchRequest $request): array => throw new RuntimeException("Cannot find {$request->term} for jane@secret.example")));
    $registry->add(new FixedSearchSource('kept'));
    consoleSearchOperator();
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);

    $answer = consoleSearchJson($reader, 'q=SECRETNAME');

    $everything = implode("\n", $logged);
    expect($answer['incomplete'])->toBeTrue()
        ->and(consoleSearchTypes($answer))->toBe(['kept'])
        ->and($everything)->toContain('Search source "slow" failed')->toContain('SQLSTATE 57014')->toContain('select pg_sleep(1) where ?::text is not null')
        ->toContain('Search source "leaky" failed')->toContain(RuntimeException::class)
        ->not->toContain('SECRETNAME')->not->toContain('secretname')->not->toContain('jane@secret.example');
});

it('stops a search at its total budget: the statement timeout shrinks to what is left, later sources are skipped, the answer is incomplete', function (): void {
    config(['platform.search.statement_timeout_ms' => 8000, 'platform.search.total_budget_ms' => 1500]);
    $registry = app(SearchRegistry::class);
    $registry->add(new FixedSearchSource('first', rows: function (): array {
        DB::select('select pg_sleep(0.3)');

        return [FixedSearchSource::row('first', 'first-1', 'First')];
    }));
    $registry->add(new FixedSearchSource('stuck', rows: function (): array {
        DB::select('select pg_sleep(10)');

        return [FixedSearchSource::row('stuck', 'stuck-1', 'Never')];
    }));
    $later = new FixedSearchSource('later');
    $registry->add($later);
    Exceptions::fake();
    consoleSearchOperator();
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);

    $started = microtime(true);
    $answer = consoleSearchJson($reader, 'q=zebra');
    $took = microtime(true) - $started;

    // The 10 s sleep is cut at the budget (about 1.2 s were left), not at the 8 s per statement.
    // The margins are wide on purpose: a loaded runner must not decide this (#732).
    expect($answer['incomplete'])->toBeTrue()
        ->and(consoleSearchTypes($answer))->toBe(['first'])
        ->and($later->requests)->toBe([])
        ->and($took)->toBeLessThan(6.0);
    Exceptions::assertReported(SearchSourceFailure::class);
});

it('skips the fuzzy pass first when the budget is half spent, and runs it when there is time', function (): void {
    $passes = [];
    $registry = app(SearchRegistry::class);
    $registry->add(new FixedSearchSource('names', rows: function (SearchRequest $request) use (&$passes): array {
        $passes[] = SearchPass::isFuzzy();
        DB::select('select pg_sleep(0.35)');
        Brand::query()->where(fn ($inner) => LikeTerm::addMatches($inner, $request->term, ['name']));

        return [];
    }));
    consoleSearchOperator();
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);

    // A loaded runner may take seconds over the 0.35 s pass, and that must not spend half of this budget (#732).
    config(['platform.search.statement_timeout_ms' => 8000, 'platform.search.total_budget_ms' => 30000]);
    $answer = consoleSearchJson($reader, 'q=zebrafinch');
    expect($passes)->toBe([false, true])->and($answer['incomplete'])->toBeFalse();

    $passes = [];
    config(['platform.search.total_budget_ms' => 600]);
    $answer = consoleSearchJson($reader, 'q=zebrafinch');
    expect($passes)->toBe([false])->and($answer['incomplete'])->toBeTrue();

    // 0 switches the budget off.
    $passes = [];
    config(['platform.search.total_budget_ms' => 0]);
    expect(consoleSearchJson($reader, 'q=zebrafinch')['incomplete'])->toBeFalse()->and($passes)->toBe([false, true]);
});

it('ranks a two-character term on the plain column: exact, starts with, then the rest', function (): void {
    foreach (['Zal', 'Alpha', 'AL', 'Aal'] as $i => $name) {
        Brand::factory()->create(['slug' => "rank-{$i}", 'name' => $name]);
    }

    // Only these brands: the test's own default brand has a random name, which may hold "al".
    $names = LikeTerm::containsOrKey(Brand::query()->where('slug', 'like', 'rank-%'), 'al', ['name'])
        ->orderBy('name')
        ->pluck('name')
        ->all();

    expect($names)->toBe(['AL', 'Alpha', 'Aal', 'Zal']);
});

it('builds the sanitized failure without the term from a query that inlined it', function (): void {
    $failure = SearchSourceFailure::of('t', new RuntimeException('boom SECRETNAME'), 'SECRETNAME');

    expect($failure->getMessage())->not->toContain('SECRETNAME')
        ->and($failure->getPrevious())->toBeNull()
        ->and((string) $failure)->not->toContain('SECRETNAME');
});

it('takes the palette\'s term in a POST body only, never from the URL, and keeps the page on ?q=', function (): void {
    $source = new FixedSearchSource;
    app(SearchRegistry::class)->add($source);
    consoleSearchOperator();
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);
    $route = Route::getRoutes()->getByName('admin.search.results');

    // A term in a URL lands in the proxy's access log on every pause in typing.
    expect($route->methods())->not->toContain('GET')
        ->and(app('router')->gatherRouteMiddleware($route))->toContain(PreventRequestForgery::class)
        ->and($route->gatherMiddleware())->toContain(NoStoreResponses::class, 'throttle:platform-search');
    $this->actingAs($reader)->getJson('http://'.CONSOLE_SEARCH_HOST.'/admin/search/results?q=zebra')->assertStatus(405);
    app()->forgetScopedInstances();

    $answer = $this->actingAs($reader)->postJson('http://'.CONSOLE_SEARCH_HOST.'/admin/search/results?q=zebra', [])->assertOk()->json();
    app()->forgetScopedInstances();
    expect($answer['groups'])->toBe([])->and($source->requests)->toBe([]);

    $this->actingAs($reader)->postJson('http://'.CONSOLE_SEARCH_HOST.'/admin/search/results', ['q' => 'zebra', 'types' => ['fixture']])
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('groups.0.type', 'fixture');
    app()->forgetScopedInstances();

    $this->actingAs($reader)->get('http://'.CONSOLE_SEARCH_HOST.'/admin/search?q=zebra')->assertOk();
});

it('refuses a type registered twice', function (): void {
    $registry = new SearchRegistry;
    $registry->add(new FixedSearchSource('same'));
    $registry->add(new FixedSearchSource('same'));
})->throws(InvalidArgumentException::class);

it('runs no source for a term under two characters and answers 200', function (): void {
    $source = new FixedSearchSource;
    app(SearchRegistry::class)->add($source);
    consoleSearchOperator();
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);

    foreach (['', 'a', '  a ', '%'] as $term) {
        $answer = consoleSearchJson($reader, 'q='.urlencode($term));
        expect($answer['tooShort'])->toBeTrue()->and($answer['groups'])->toBe([]);
    }

    expect($source->requests)->toBe([]);

    $answer = consoleSearchJson($reader, 'q=ab');
    expect($answer['tooShort'])->toBeFalse()->and($source->requests)->toHaveCount(1);
});

it('runs no source for a term of combining marks, which fold to nothing and would match every row', function (): void {
    $source = new FixedSearchSource;
    app(SearchRegistry::class)->add($source);
    consoleSearchOperator();
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);

    $answer = consoleSearchJson($reader, 'q='.urlencode("\u{0301}\u{0301}\u{0301}"));

    expect($answer['groups'])->toBe([])->and($source->requests)->toBe([]);

    consoleSearchJson($reader, 'q='.urlencode("e\u{0301}x"));
    expect($source->requests)->toHaveCount(1);
});

it('trims and caps the term and hands the source the cleaned term', function (): void {
    $source = new FixedSearchSource;
    app(SearchRegistry::class)->add($source);
    consoleSearchOperator();
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);

    consoleSearchJson($reader, 'q='.urlencode("  mara \n  lindqvist  "));
    consoleSearchJson($reader, 'q='.str_repeat('x', 400));

    expect($source->requests[0]->term)->toBe('mara lindqvist')
        ->and(mb_strlen($source->requests[1]->term))->toBe(100);
});

it('answers a malformed query with a validation error, not a 500', function (): void {
    consoleSearchOperator();
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);

    $this->actingAs($reader)->postJson('http://'.CONSOLE_SEARCH_HOST.'/admin/search/results', searchRequestBody('q[]=x'))->assertStatus(422);
    $this->actingAs($reader)->postJson('http://'.CONSOLE_SEARCH_HOST.'/admin/search/results', searchRequestBody('q=ab&scope=everything'))->assertStatus(422);
    $this->actingAs($reader)->postJson('http://'.CONSOLE_SEARCH_HOST.'/admin/search/results', searchRequestBody('q=ab&limit=500'))->assertStatus(422);
});

it('narrows by type before any source runs, and caps the limit per source', function (): void {
    $one = new FixedSearchSource('one');
    $two = new FixedSearchSource('two');
    $registry = app(SearchRegistry::class);
    $registry->add($one);
    $registry->add($two);
    consoleSearchOperator();
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);

    $answer = consoleSearchJson($reader, 'q=zebra&types[]=two&limit=5');

    expect(consoleSearchTypes($answer))->toBe(['two'])
        ->and($one->requests)->toBe([])
        ->and($two->requests[0]->limit)->toBe(5);
});

it('puts an exact hit on top and flags a group that hit its limit', function (): void {
    $registry = app(SearchRegistry::class);
    $registry->add(new FixedSearchSource('sample-order', rows: fn (SearchRequest $r): array => [
        FixedSearchSource::row('sample-order', 'o1', 'First'),
        FixedSearchSource::row('sample-order', 'o2', 'Second', exact: true),
    ]));
    consoleSearchOperator();
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);

    $answer = consoleSearchJson($reader, 'q=zebra&limit=2');

    expect(array_column($answer['groups'][0]['results'], 'id'))->toBe(['o2', 'o1'])
        ->and($answer['groups'][0]['capped'])->toBeTrue()
        ->and($answer['groups'][0]['count'])->toBe(2);
});

it('audits a search that returned personal data with who, when and how many, and never the term', function (): void {
    app(SearchRegistry::class)->add(new FixedSearchSource('person', rows: fn (SearchRequest $r): array => [
        FixedSearchSource::row('person', 'p1', 'Mara Lindqvist', personal: true),
        FixedSearchSource::row('person', 'p2', 'Marek Novak', personal: true),
        FixedSearchSource::row('person', 'p3', 'A team', personal: false),
    ]));
    consoleSearchOperator();
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);

    consoleSearchJson($reader, 'q=zebrafinch');

    $entries = DB::table('audit_log_entries')->where('action', 'platform.console-search')->get();
    expect($entries)->toHaveCount(1);

    $entry = $entries->first();
    expect($entry->actor_user_id)->toBe((string) $reader->getKey())
        ->and($entry->occurred_at)->not->toBeNull()
        ->and(json_decode((string) $entry->context, true))->toMatchArray(['result_count' => 3, 'personal_count' => 2, 'scope' => 'all'])
        ->and(json_encode((array) $entry))->not->toContain('zebrafinch');

    // Every column of every audit row, anywhere: the term is nowhere.
    expect(json_encode(DB::table('audit_log_entries')->get()))->not->toContain('zebrafinch');
});

it('leaves no audit entry for a search without personal data or without a hit', function (): void {
    app(SearchRegistry::class)->add(new FixedSearchSource('thing'));
    consoleSearchOperator();
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);

    consoleSearchJson($reader, 'q=zebrafinch');
    consoleSearchJson($reader, 'q=a');

    expect(DB::table('audit_log_entries')->where('action', 'platform.console-search')->count())->toBe(0);
});

it('throttles the search per person and answers 429', function (): void {
    app(SearchRegistry::class)->add(new FixedSearchSource);
    consoleSearchOperator();
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);
    [, $other] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);

    for ($i = 0; $i < 60; $i++) {
        $this->actingAs($reader)->postJson('http://'.CONSOLE_SEARCH_HOST.'/admin/search/results', searchRequestBody('q=a'))->assertOk();
        app()->forgetScopedInstances();
    }

    $this->actingAs($reader)->postJson('http://'.CONSOLE_SEARCH_HOST.'/admin/search/results', searchRequestBody('q=a'))->assertStatus(429);
    app()->forgetScopedInstances();

    // Per person: somebody else is not locked out by it.
    $this->actingAs($other)->postJson('http://'.CONSOLE_SEARCH_HOST.'/admin/search/results', searchRequestBody('q=a'))->assertOk();
});

it('renders the same answer as a page from the same search', function (): void {
    app(SearchRegistry::class)->add(new FixedSearchSource('thing'));
    consoleSearchOperator();
    [, $reader] = dashboardConsoleOperator(['platform.view-diagnostics'], CONSOLE_SEARCH_HOST);

    $api = consoleSearchJson($reader, 'q=zebra');

    $this->actingAs($reader)->get('http://'.CONSOLE_SEARCH_HOST.'/admin/search?q=zebra')
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/search/Index')
            ->where('search.term', 'zebra')
            ->where('search.groups.0.type', 'thing')
            ->where('search.groups.0.results.0.id', $api['groups'][0]['results'][0]['id']));
});

it('keeps a row\'s link on the console host', function (): void {
    new SearchResult(id: '1', type: 't', typeLabel: 'T', title: 'x', url: 'https://elsewhere.example/x');
})->throws(InvalidArgumentException::class);

it('refuses a badge state that is not one of the three', function (): void {
    new SearchResult(id: '1', type: 't', typeLabel: 'T', title: 'x', url: '/admin/x', badge: 'Hot', badgeState: 'on-fire');
})->throws(InvalidArgumentException::class);

it('escapes the LIKE wildcards of a term', function (): void {
    expect(LikeTerm::escape('100%_a\\b'))->toBe('100\\%\\_a\\\\b')
        ->and(LikeTerm::clean("  a\t b  "))->toBe('a b');
});
