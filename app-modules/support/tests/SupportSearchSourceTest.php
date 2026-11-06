<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Support\Models\SupportRequest;

/**
 * Support requests in the console search (#677, D-SRC-06): the inbox's own
 * Query, so `VisibleRequests` decides who finds what. The reporter's address
 * is not searchable and never printed; a message snippet appears only for a
 * person who may read the request, as plain text.
 */
function supportSearchSetup(array $permissions = ['platform.access-admin', 'support.view-requests']): array
{
    [$operator, $admin] = eventsAdminOperator($permissions);
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sup-search-a', 'name' => 'Alpha']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sup-search-b', 'name' => 'Beta']);

    return [$operator, $admin, $a, $b];
}

/** @param array<string, mixed> $session */
function supportSearchJson(object $user, string $query, array $session = []): array
{
    $json = test()->actingAs($user)->withSession($session)
        ->postJson('http://admin.eventsadmin.test/admin/search/results', searchRequestBody($query))
        ->assertOk()
        ->json();
    app()->forgetScopedInstances();

    // A source that throws loses its group silently; the answer says so.
    expect($json['incomplete'])->toBeFalse();

    return $json;
}

/** @return list<array<string, mixed>> */
function supportSearchRows(array $answer): array
{
    foreach ($answer['groups'] as $group) {
        if ($group['type'] === 'support-request') {
            return $group['results'];
        }
    }

    return [];
}

/** @return list<string> */
function supportSearchIds(array $answer): array
{
    return array_column(supportSearchRows($answer), 'id');
}

it('finds a request by reference, message and external reference, and shows what the inbox shows', function (): void {
    [, $admin, $a] = supportSearchSetup();
    $request = SupportRequest::factory()->filedOnBrand($a->getKey())->byGuest('jane.doe@example.org')->create([
        'message' => 'The checkout button never reacts on my phone.',
        'external_reference' => 'JIRA-4711',
    ]);

    $byMessage = supportSearchJson($admin, 'q=checkout+button');
    $byExternal = supportSearchJson($admin, 'q=jira-47');
    $byReference = supportSearchJson($admin, 'q='.$request->reference());
    $byId = supportSearchJson($admin, 'q='.$request->getKey());

    expect(supportSearchIds($byMessage))->toBe([$request->getKey()])
        ->and(supportSearchIds($byExternal))->toBe([$request->getKey()])
        ->and(supportSearchIds($byReference))->toBe([$request->getKey()])
        ->and(supportSearchIds($byId))->toBe([$request->getKey()])
        ->and($byMessage['groups'][0]['label'])->toBe('Support requests')
        ->and(supportSearchRows($byReference)[0])->toMatchArray([
            'title' => $request->reference(),
            'url' => '/admin/support-requests/'.$request->getKey(),
            'subtitle' => 'Something does not work · Alpha · j***@example.org',
            'badge' => 'Received',
            'badgeState' => 'warning',
            'snippet' => null,
            'personal' => true,
            'exact' => true,
        ]);
});

it('is not searchable by the reporter address', function (): void {
    [, $admin, $a] = supportSearchSetup(['platform.access-admin', 'support.view-requests', 'support.view-reporter-contact']);
    SupportRequest::factory()->filedOnBrand($a->getKey())->byGuest('jane.doe@example.org')->create(['message' => 'It does not load.']);

    expect(supportSearchIds(supportSearchJson($admin, 'q=jane.doe')))->toBe([])
        ->and(supportSearchIds(supportSearchJson($admin, 'q=example.org')))->toBe([])
        ->and(supportSearchIds(supportSearchJson($admin, 'q='.urlencode('jane.doe@example.org'))))->toBe([]);
});

it('never prints the unmasked contact, with or without view-reporter-contact', function (): void {
    [$operator, $admin, $a] = supportSearchSetup(['platform.access-admin', 'support.view-requests', 'support.view-reporter-contact']);
    $account = User::factory()->create(['email' => 'account.holder@example.net']);
    SupportRequest::factory()->filedOnBrand($a->getKey())->byGuest('jane.doe@example.org')->create(['message' => 'Contact leak probe one.']);
    SupportRequest::factory()->filedOnBrand($a->getKey())->byUser((string) $account->getKey())->create(['message' => 'Contact leak probe two.']);

    $holder = supportSearchJson($admin, 'q=leak+probe');
    $reader = supportSearchJson(brandConsoleUser($a, ['platform.access-admin', 'support.view-requests']), 'q=leak+probe');

    foreach ([$holder, $reader] as $answer) {
        $json = json_encode($answer, JSON_THROW_ON_ERROR);

        expect(supportSearchIds($answer))->toHaveCount(2)
            ->and($json)->not->toContain('jane.doe@example.org')
            ->and($json)->not->toContain('account.holder')
            ->and($json)->not->toContain((string) $account->getKey())
            ->and($json)->toContain('j***@example.org')
            ->and($json)->toContain('Account');
    }
});

it('adds a plain, short excerpt around the hit and nothing when another column matched', function (): void {
    [, $admin, $a] = supportSearchSetup();
    $long = str_repeat('Alpha beta gamma delta. ', 12)."The <script>alert(1)</script>\n\n\tvoucher failed\u{0007} twice. ".str_repeat('Omega sigma tau. ', 12);
    $request = SupportRequest::factory()->filedOnBrand($a->getKey())->create(['message' => $long, 'external_reference' => 'EXT-1']);

    $row = supportSearchRows(supportSearchJson($admin, 'q=voucher+failed'))[0];

    expect($row['snippet'])->toContain('voucher failed twice.')
        ->and($row['snippet'])->toContain('<script>alert(1)</script>')
        ->and($row['snippet'])->not->toMatch('/[\n\t\x07]/')
        ->and(mb_strlen($row['snippet']))->toBeLessThan(160)
        ->and($row['snippet'])->toStartWith('…')
        ->and($row['snippet'])->toEndWith('…')
        ->and($row['personal'])->toBeTrue();

    $byReference = supportSearchRows(supportSearchJson($admin, 'q=ext-1'))[0];
    expect($byReference['id'])->toBe($request->getKey())
        ->and($byReference['snippet'])->toBeNull();
});

it('offers no group to a person without the capability, and no error', function (): void {
    [, $admin, $a] = supportSearchSetup(['platform.access-admin']);
    SupportRequest::factory()->filedOnBrand($a->getKey())->create(['message' => 'Hidden from this person.']);

    $answer = supportSearchJson($admin, 'q=hidden+from');

    expect(supportSearchRows($answer))->toBe([])
        ->and($answer['groups'])->toBe([]);
});

it('treats % and _ in the term as themselves', function (): void {
    [, $admin, $a] = supportSearchSetup();
    $percent = SupportRequest::factory()->filedOnBrand($a->getKey())->create(['message' => 'Saved 100% of the cart.']);
    SupportRequest::factory()->filedOnBrand($a->getKey())->create(['message' => 'Saved 100 of the cart.']);
    $under = SupportRequest::factory()->filedOnBrand($a->getKey())->create(['message' => 'The snake_case field is empty.']);
    SupportRequest::factory()->filedOnBrand($a->getKey())->create(['message' => 'The snakexcase field is empty.']);

    expect(supportSearchIds(supportSearchJson($admin, 'q='.urlencode('100%'))))->toBe([$percent->getKey()])
        ->and(supportSearchIds(supportSearchJson($admin, 'q='.urlencode('e_c'))))->toBe([$under->getKey()])
        ->and(supportSearchIds(supportSearchJson($admin, 'q='.urlencode('0%'))))->toBe([$percent->getKey()]);
});

it('shows a brand-level person what the inbox shows them, nothing more', function (): void {
    [$operator, , $a, $b] = supportSearchSetup();
    $mine = brandConsoleUser($a, ['platform.access-admin', 'support.view-requests']);
    $other = User::factory()->create();

    $own = SupportRequest::factory()->byUser((string) $mine->getKey())->create(['message' => 'Needle: my own console report.']);
    SupportRequest::factory()->byUser((string) $other->getKey())->create(['message' => 'Needle: somebody else console report.']);
    $onA = SupportRequest::factory()->filedOnBrand($a->getKey())->create(['message' => 'Needle: filed on Alpha.']);
    SupportRequest::factory()->filedOnBrand($b->getKey())->create(['message' => 'Needle: filed on Beta.']);

    $found = supportSearchIds(supportSearchJson($mine, 'q=needle'));

    expect($found)->toEqualCanonicalizing([$own->getKey(), $onA->getKey()]);

    // The inbox itself, same person, state cleared and the same term.
    $list = test()->actingAs($mine)->get('http://admin.eventsadmin.test/admin/support-requests?state=all&search=needle')->assertOk();
    app()->forgetScopedInstances();

    expect(collect($list->viewData('page')['props']['requests']['data'])->pluck('id')->all())->toEqualCanonicalizing($found);
});

it('does not show a brand-level person another brand\'s identical message', function (): void {
    [, , $a, $b] = supportSearchSetup();
    $mine = brandConsoleUser($a, ['platform.access-admin', 'support.view-requests']);
    $onA = SupportRequest::factory()->filedOnBrand($a->getKey())->create(['message' => 'Identical words in two brands.']);
    $onB = SupportRequest::factory()->filedOnBrand($b->getKey())->create(['message' => 'Identical words in two brands.']);

    $ids = supportSearchIds(supportSearchJson($mine, 'q=identical+words'));

    expect($ids)->toBe([$onA->getKey()])
        ->and(json_encode(supportSearchJson($mine, 'q=identical+words')))->not->toContain($onB->getKey());
});

it('keeps VisibleRequests\' reach for an operator-level person: every brand and the brandless reports, with no operator filter yet (#676)', function (): void {
    [, $admin, $a, $b] = supportSearchSetup();
    $foreign = Brand::factory()->create(['slug' => 'sup-search-foreign', 'operator_id' => Operator::factory()]);
    $ids = [
        SupportRequest::factory()->filedOnBrand($a->getKey())->create(['message' => 'Reach probe on Alpha.'])->getKey(),
        SupportRequest::factory()->filedOnBrand($b->getKey())->create(['message' => 'Reach probe on Beta.'])->getKey(),
        SupportRequest::factory()->create(['message' => 'Reach probe on the console.'])->getKey(),
    ];
    $foreignId = SupportRequest::factory()->filedOnBrand($foreign->getKey())->create(['message' => 'Reach probe on a foreign operator.'])->getKey();

    $found = supportSearchIds(supportSearchJson($admin, 'q=reach+probe'));

    expect($found)->toContain(...$ids)
        // #676: VisibleRequests has no operator filter, so the inbox shows this one too and the search inherits that.
        ->and($found)->toContain($foreignId);
});

it('narrows to the picked brand: its reports, and a brand user\'s own console reports', function (): void {
    [, $admin, $a, $b] = supportSearchSetup();
    $onA = SupportRequest::factory()->filedOnBrand($a->getKey())->create(['message' => 'Pick probe on Alpha.']);
    SupportRequest::factory()->filedOnBrand($b->getKey())->create(['message' => 'Pick probe on Beta.']);
    SupportRequest::factory()->create(['message' => 'Pick probe on the console.']);

    $operatorPick = supportSearchIds(supportSearchJson($admin, 'q=pick+probe&scope=brand', [ConsoleSelection::SESSION_BRAND => $a->getKey()]));
    expect($operatorPick)->toBe([$onA->getKey()]);

    $mine = brandConsoleUser($a, ['platform.access-admin', 'support.view-requests']);
    brandConsoleUser($b, ['platform.access-admin', 'support.view-requests'], $mine);
    $own = SupportRequest::factory()->byUser((string) $mine->getKey())->create(['message' => 'Pick probe, my own console report.']);

    $picked = supportSearchIds(supportSearchJson($mine, 'q=pick+probe&scope=brand', [ConsoleSelection::SESSION_BRAND => $a->getKey()]));
    expect($picked)->toEqualCanonicalizing([$onA->getKey(), $own->getKey()]);
});

it('opens the detail page a result links to', function (): void {
    [, $admin, $a] = supportSearchSetup();
    $mine = brandConsoleUser($a, ['platform.access-admin', 'support.view-requests']);
    SupportRequest::factory()->filedOnBrand($a->getKey())->create(['message' => 'Link probe on Alpha.']);
    SupportRequest::factory()->byUser((string) $mine->getKey())->create(['message' => 'Link probe, my console report.']);

    foreach ([$admin, $mine] as $person) {
        foreach (supportSearchRows(supportSearchJson($person, 'q=link+probe')) as $row) {
            test()->actingAs($person)->get('http://admin.eventsadmin.test'.$row['url'])->assertOk();
            app()->forgetScopedInstances();
        }
    }
});

it('asks the database the same number of questions for one hit and for many', function (): void {
    [, $admin, $a] = supportSearchSetup();
    $count = function () use ($admin): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        supportSearchJson($admin, 'q=budget+probe');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    SupportRequest::factory()->filedOnBrand($a->getKey())->create(['message' => 'Budget probe 1']);
    // The first request pays for cold permission and feature caches.
    $count();
    $one = $count();
    SupportRequest::factory()->count(8)->filedOnBrand($a->getKey())->create(['message' => 'Budget probe more']);
    $many = $count();

    expect($many)->toBe($one);
});

it('returns at most the limit', function (): void {
    [, $admin, $a] = supportSearchSetup();
    SupportRequest::factory()->count(5)->filedOnBrand($a->getKey())->create(['message' => 'Limit probe.']);

    $answer = supportSearchJson($admin, 'q=limit+probe&limit=3');

    expect(supportSearchRows($answer))->toHaveCount(3)
        ->and($answer['groups'][0]['capped'])->toBeTrue();
});

it('finds words of a message that are not next to each other, with a flat excerpt, and only in requests the person may read', function (): void {
    [$operator, , $a, $b] = supportSearchSetup();
    $mine = brandConsoleUser($a, ['platform.access-admin', 'support.view-requests']);
    $other = User::factory()->create();

    $onA = SupportRequest::factory()->filedOnBrand($a->getKey())->create(['message' => "The voucher of Herr Müller\n\tfailed **twice** at the door."]);
    SupportRequest::factory()->filedOnBrand($b->getKey())->create(['message' => 'Another voucher failed twice on Beta.']);
    SupportRequest::factory()->byUser((string) $other->getKey())->create(['message' => 'Somebody else: the voucher failed twice.']);

    $answer = supportSearchJson($mine, 'q='.urlencode('twice voucher'));
    $rows = supportSearchRows($answer);

    expect(supportSearchIds($answer))->toBe([$onA->getKey()])
        ->and($rows[0]['snippet'])->toBe('The voucher of Herr Müller failed **twice** at the door.')
        ->and(supportSearchIds(supportSearchJson($mine, 'q=muller')))->toBe([$onA->getKey()]);

    // The inbox's own list shows exactly the same requests for this person.
    expect(supportSearchIds(supportSearchJson($mine, 'q=voucher')))->toBe([$onA->getKey()]);
});
