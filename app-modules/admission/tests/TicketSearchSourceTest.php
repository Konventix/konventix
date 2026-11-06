<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Support\TicketReference;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleSelection;
use Laravel\Pennant\Feature;

/**
 * Tickets in the console search (#677, D-SRC-06): the attendee list's match
 * across events through `AttendeeSearchQuery`, behind
 * `admission.check-in-attendees`, personal on every row, inside the person's
 * brands, `%` and `_` literal, a fixed query count. Helpers are prefixed
 * `ticketSearch*` (Pest helpers are process-global).
 */

/**
 * @param  list<string>  $permissions
 * @return array{0: User, 1: Brand, 2: Brand}
 */
function ticketSearchSetup(array $permissions = ['platform.access-admin', 'admission.check-in-attendees']): array
{
    [$operator, $admin] = identityConsoleAdmin($permissions);
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'tkt-search-a', 'name' => 'Alpha']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'tkt-search-b', 'name' => 'Beta']);

    foreach ([$a, $b] as $brand) {
        Feature::for($brand)->activate(app(ModuleGate::class)->featureName('admission'));
    }

    return [$admin, $a, $b];
}

/** @return array<string, mixed> */
function ticketSearchJson(object $user, string $query, array $session = []): array
{
    $json = test()->actingAs($user)->withSession($session)
        ->postJson('http://admin.console-admin.test/admin/search/results', searchRequestBody($query))
        ->assertOk()
        ->json();
    app()->forgetScopedInstances();

    return $json;
}

/** @return list<array<string, mixed>> */
function ticketSearchRows(array $answer): array
{
    foreach ($answer['groups'] as $group) {
        if ($group['type'] === 'ticket') {
            return $group['results'];
        }
    }

    return [];
}

/** @return list<string> */
function ticketSearchIds(array $answer): array
{
    return array_column(ticketSearchRows($answer), 'id');
}

/**
 * Three tickets of two events whose every searchable value is distinct.
 *
 * @return array{a: Admission, b: Admission, c: Admission, event1: string, event2: string}
 */
function ticketSearchTrio(Brand $brand): array
{
    app(BrandContext::class)->set($brand);
    $event1 = (string) Str::ulid();
    $event2 = (string) Str::ulid();
    ticketEventSummary($brand, $event1, ['name' => 'Spring Fest']);
    ticketEventSummary($brand, $event2, ['name' => 'Autumn Fest']);
    $person = fn (string $name, string $username, string $email) => ticketPerson(['display_name' => $name, 'username' => $username, 'email' => $email]);

    return [
        'a' => attendeeTicket($brand, $event1, $person('Erika Musterfrau', 'erika-m', 'erika@holders.test'), $person('Bernd Kaufmann', 'bernd-k', 'bernd@buyers.test'), 'Weekend Pass'),
        'b' => attendeeTicket($brand, $event2, $person('Hans Zimmer', 'hans-z', 'hans@holders.test'), $person('Clara Einkauf', 'clara-e', 'clara@buyers.test'), 'Day Ticket'),
        'c' => attendeeTicket($brand, $event1, null, $person('Dora Order', 'dora-o', 'dora@buyers.test'), 'Student Pass'),
        'event1' => $event1,
        'event2' => $event2,
    ];
}

it('finds a ticket by each field the attendee list searches, across events', function (string $term, string $expected): void {
    [$admin, $a] = ticketSearchSetup();
    $trio = ticketSearchTrio($a);

    $term = match ($term) {
        'reference' => TicketReference::of($trio['b']->id),
        'reference without hyphen' => str_replace('-', '', TicketReference::of($trio['c']->id)),
        'admission id' => $trio['c']->id,
        'registration id' => (string) $trio['b']->registration_id,
        default => $term,
    };

    expect(ticketSearchIds(ticketSearchJson($admin, 'q='.urlencode($term))))->toBe([$trio[$expected]->id]);
})->with([
    'holder name' => ['musterfrau', 'a'],
    'holder username' => ['hans-z', 'b'],
    'holder email' => ['erika@holders', 'a'],
    'buyer name' => ['Einkauf', 'b'],
    'buyer username' => ['dora-o', 'c'],
    'buyer email' => ['bernd@buyers', 'a'],
    'reference' => ['reference', 'b'],
    'reference without hyphen' => ['reference without hyphen', 'c'],
    'admission id' => ['admission id', 'c'],
    'registration id' => ['registration id', 'b'],
    'ticket type' => ['weekend', 'a'],
]);

it('shows what the attendee list shows of a ticket and marks it personal', function (): void {
    [$admin, $a] = ticketSearchSetup();
    $trio = ticketSearchTrio($a);

    expect(ticketSearchRows(ticketSearchJson($admin, 'q=musterfrau'))[0])->toMatchArray([
        'id' => $trio['a']->id,
        'type' => 'ticket',
        'title' => 'Erika Musterfrau',
        'subtitle' => TicketReference::of($trio['a']->id).' · Weekend Pass · Spring Fest',
        'snippet' => 'erika@holders.test',
        'badge' => 'Issued',
        'url' => '/admin/tickets/'.$trio['a']->id,
        'personal' => true,
        'exact' => false,
    ]);

    // No holder: the buyer's name and e-mail, as the list does.
    $row = ticketSearchRows(ticketSearchJson($admin, 'q=dora-o'))[0];
    expect($row['title'])->toBe('Dora Order')->and($row['snippet'])->toBe('dora@buyers.test');
});

it('opens the ticket page for the person who found it', function (): void {
    [$admin, $a] = ticketSearchSetup();
    ticketSearchTrio($a);

    $row = ticketSearchRows(ticketSearchJson($admin, 'q=musterfrau'))[0];

    test()->actingAs($admin)->get('http://admin.console-admin.test'.$row['url'])->assertOk();
});

it('marks a pasted ticket id or reference as an exact hit', function (): void {
    [$admin, $a] = ticketSearchSetup();
    $trio = ticketSearchTrio($a);

    expect(ticketSearchRows(ticketSearchJson($admin, 'q='.strtoupper($trio['a']->id)))[0]['exact'])->toBeTrue()
        ->and(ticketSearchRows(ticketSearchJson($admin, 'q='.urlencode(TicketReference::of($trio['b']->id))))[0]['exact'])->toBeTrue()
        ->and(ticketSearchRows(ticketSearchJson($admin, 'q=musterfrau'))[0]['exact'])->toBeFalse();
});

it('treats % and _ in the term as themselves', function (): void {
    [$admin, $a] = ticketSearchSetup();
    app(BrandContext::class)->set($a);
    $event = (string) Str::ulid();
    $snake = attendeeTicket($a, $event, ticketPerson(['display_name' => 'Snake_case Holder']));
    attendeeTicket($a, $event, ticketPerson(['display_name' => 'Snakexcase Holder']));
    $percent = attendeeTicket($a, $event, ticketPerson(['display_name' => '100% Holder']));
    attendeeTicket($a, $event, ticketPerson(['display_name' => '100 Holder']));

    expect(ticketSearchIds(ticketSearchJson($admin, 'q='.urlencode('e_c'))))->toBe([$snake->id])
        ->and(ticketSearchIds(ticketSearchJson($admin, 'q='.urlencode('0%'))))->toBe([$percent->id]);
});

it('gives a person without the capability no group and no error', function (): void {
    [$admin, $a] = ticketSearchSetup(['platform.access-admin']);
    ticketSearchTrio($a);

    $answer = ticketSearchJson($admin, 'q=musterfrau');

    expect($answer['groups'])->toBe([])
        ->and($answer['incomplete'])->toBeFalse()
        ->and(DB::table('audit_log_entries')->where('action', 'platform.console-search')->count())->toBe(0);
});

it('stays inside the person\'s brand, also when another brand holds the identical name', function (): void {
    [, $a, $b] = ticketSearchSetup();
    $user = brandConsoleUser($a, ['platform.access-admin', 'admission.check-in-attendees']);
    app(BrandContext::class)->set($a);
    $own = attendeeTicket($a, (string) Str::ulid(), ticketPerson(['display_name' => 'Twin Holder']));
    app(BrandContext::class)->set($b);
    attendeeTicket($b, (string) Str::ulid(), ticketPerson(['display_name' => 'Twin Holder']));

    expect(ticketSearchIds(ticketSearchJson($user, 'q=twin', [ConsoleSelection::SESSION_BRAND => $a->getKey()])))->toBe([$own->id]);
});

it('narrows to the picked brand and event', function (): void {
    [$admin, $a, $b] = ticketSearchSetup();
    $trio = ticketSearchTrio($a);
    app(BrandContext::class)->set($b);
    attendeeTicket($b, (string) Str::ulid(), ticketPerson(['display_name' => 'Elsewhere Holder', 'email' => 'x@holders.test']));

    expect(ticketSearchIds(ticketSearchJson($admin, 'q=holders.test')))->toHaveCount(3);

    $event = ticketSearchJson($admin, 'q=holders.test&scope=event', [ConsoleSelection::SESSION_BRAND => $a->getKey(), ConsoleSelection::SESSION_EVENT => $trio['event2']]);

    expect(ticketSearchIds($event))->toBe([$trio['b']->id]);
});

it('audits a search that returned tickets, without the term', function (): void {
    [$admin, $a] = ticketSearchSetup();
    ticketSearchTrio($a);

    ticketSearchJson($admin, 'q=musterfrau');

    $entry = DB::table('audit_log_entries')->where('action', 'platform.console-search')->first();
    expect($entry)->not->toBeNull()
        ->and(json_decode((string) $entry->context, true))->toMatchArray(['result_count' => 1, 'personal_count' => 1])
        ->and(json_encode(DB::table('audit_log_entries')->get()))->not->toContain('musterfrau');
});

it('runs the same number of queries for one hit and for many, and honours the limit', function (): void {
    [$admin, $a] = ticketSearchSetup();
    $event = (string) Str::ulid();
    app(BrandContext::class)->set($a);
    ticketEventSummary($a, $event, ['name' => 'Bulk Fest']);
    $count = function () use ($admin): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ticketSearchJson($admin, 'q=bulk');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    attendeeTicket($a, $event, ticketPerson(['display_name' => 'Bulk Holder 0']), ticketPerson(['display_name' => 'Bulk Buyer 0']), 'Bulk Pass');
    // The first request warms the permission and role caches, which only it pays for.
    $count();
    $one = $count();

    for ($i = 1; $i <= 5; $i++) {
        app(BrandContext::class)->set($a);
        attendeeTicket($a, $event, ticketPerson(['display_name' => "Bulk Holder {$i}"]), ticketPerson(['display_name' => "Bulk Buyer {$i}"]), 'Bulk Pass');
    }

    expect($count())->toBe($one)
        ->and(ticketSearchRows(ticketSearchJson($admin, 'q=bulk&limit=2')))->toHaveCount(2);
});
