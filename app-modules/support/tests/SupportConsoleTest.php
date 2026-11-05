<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Enums\SupportCategory;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Models\SupportRequest;

/**
 * The console inbox and one report's detail page (design §9.1, §9.2).
 *
 * Two things here are worth stating out loud, because they are the reasons
 * this module looks different from every other console surface:
 *
 * - **The list spans brands, and includes the brandless rows.**
 *   `SupportRequest` carries no `BelongsToBrand`, so nothing has to escape
 *   `BrandScope` and nothing hardens to zero on the admin host (ADR-0029,
 *   ADR-0050 §1). A report filed on the operator console has no brand at
 *   all and still has to be findable — that case is asserted first.
 * - **Three capabilities, three different answers.** Reading the inbox,
 *   acting on a report and seeing who sent it are separate, and the last
 *   one is audited every single time (§10.8).
 */
beforeEach(function (): void {
    $this->operator = supportOperator('admin.support-console.test');
    $this->brand = $this->withBrand();
    $this->brand->forceFill(['operator_id' => $this->operator->getKey()])->save();
});

it('refuses the inbox to a console account without the view capability', function (): void {
    $admin = supportConsoleUser($this->operator, [], 'Console Only');

    $this->actingAs($admin)
        ->get('http://admin.support-console.test/admin/support-requests')
        ->assertForbidden();
});

it('lists reports of every brand and the brandless ones filed on the console', function (): void {
    $admin = supportConsoleUser($this->operator);

    $other = Brand::factory()->for($this->operator)->create();

    SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    SupportRequest::factory()->filedOnBrand($other->id)->create();
    // No brand at all: the case a global BrandScope would have hidden.
    SupportRequest::factory()->create();

    $this->actingAs($admin)
        ->get('http://admin.support-console.test/admin/support-requests')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/support-requests/Index')
            ->has('requests.data', 3)
            ->where('requests.data', fn ($rows): bool => collect($rows)
                ->pluck('brandLabel')
                ->contains('Console')));
});

it('defaults to the open pile and shows everything only when the filter is cleared', function (): void {
    $admin = supportConsoleUser($this->operator);

    SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    SupportRequest::factory()
        ->filedOnBrand($this->brand->id)
        ->inState(SupportRequestState::Resolved)
        ->create();

    $this->actingAs($admin)
        ->get('http://admin.support-console.test/admin/support-requests')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('requests.data', 1));

    $this->actingAs($admin)
        ->get('http://admin.support-console.test/admin/support-requests?state=all')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('requests.data', 2));
});

it('filters by state, category, brand and the known-issue mark', function (): void {
    $admin = supportConsoleUser($this->operator);

    $purchase = SupportRequest::factory()
        ->filedOnBrand($this->brand->id)
        ->categories([SupportCategory::PurchaseAffected])
        ->knownIssue('The payment page is slow right now.')
        ->create();

    SupportRequest::factory()
        ->filedOnBrand($this->brand->id)
        ->categories([SupportCategory::Display])
        ->inState(SupportRequestState::InProgress)
        ->create();

    $console = SupportRequest::factory()->create();

    $get = fn (string $query) => $this->actingAs($admin)
        ->get('http://admin.support-console.test/admin/support-requests?'.$query)
        ->assertOk();

    $get('category=purchase_affected')
        ->assertInertia(fn ($page) => $page
            ->has('requests.data', 1)
            ->where('requests.data.0.id', $purchase->id));

    $get('state=in_progress')
        ->assertInertia(fn ($page) => $page->has('requests.data', 1));

    $get('brand=console')
        ->assertInertia(fn ($page) => $page
            ->has('requests.data', 1)
            ->where('requests.data.0.id', $console->id));

    $get('brand='.$this->brand->id)
        ->assertInertia(fn ($page) => $page->has('requests.data', 2));

    $get('known_issue=yes')
        ->assertInertia(fn ($page) => $page
            ->has('requests.data', 1)
            ->where('requests.data.0.isKnownIssue', true));

    $get('known_issue=no')
        ->assertInertia(fn ($page) => $page->has('requests.data', 2));
});

it('finds a report by its reference, its message and its external reference', function (): void {
    $admin = supportConsoleUser($this->operator);

    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create([
        'message' => 'The seat map shows nothing at all on my tablet.',
        'external_reference' => 'GL-4711',
    ]);
    SupportRequest::factory()->filedOnBrand($this->brand->id)->create([
        'message' => 'Everything is fine, just a suggestion about colours.',
    ]);

    foreach ([$request->reference(), 'seat map', 'GL-4711'] as $term) {
        $this->actingAs($admin)
            ->get('http://admin.support-console.test/admin/support-requests?search='.urlencode($term))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('requests.data', 1)
                ->where('requests.data.0.id', $request->id));
    }
});

it('never puts the reporter address in the inbox, however capable the reader is', function (): void {
    $admin = supportConsoleUser($this->operator);

    SupportRequest::factory()
        ->filedOnBrand($this->brand->id)
        ->byGuest('visitor@example.test')
        ->create();

    $response = $this->actingAs($admin)
        ->get('http://admin.support-console.test/admin/support-requests')
        ->assertOk();

    $response->assertInertia(fn ($page) => $page
        ->where('requests.data.0.reporterLabel', 'v***@example.test'));

    expect($response->getContent())->not->toContain('visitor@example.test');
});

it('moves a report to seen the first time the console opens it, once', function (): void {
    $admin = supportConsoleUser($this->operator);

    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    expect($request->seen_at)->toBeNull();

    $this->actingAs($admin)
        ->get("http://admin.support-console.test/admin/support-requests/{$request->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/support-requests/Show')
            ->where('detail.request.state', 'seen'));

    $seenAt = $request->refresh()->seen_at;

    expect($seenAt)->not->toBeNull();

    // A second open is a no-op: the same state, no second event, and the
    // clock `support_requests_unseen_oldest_age_seconds` measures does not
    // restart.
    $this->travel(5)->minutes();

    $this->actingAs($admin)
        ->get("http://admin.support-console.test/admin/support-requests/{$request->id}")
        ->assertOk();

    expect($request->refresh()->seen_at->equalTo($seenAt))->toBeTrue()
        ->and(AuditLogEntry::query()->where('action', 'support.request.state-changed')->count())->toBe(1);
});

it('shows the unmasked contact only to a holder, and records every disclosure', function (): void {
    $request = SupportRequest::factory()
        ->filedOnBrand($this->brand->id)
        ->byGuest('reporter@example.test')
        ->create();

    $withoutContact = supportConsoleUser(
        $this->operator,
        ['support.view-requests', 'support.triage-requests'],
        'No Contact',
    );

    $this->actingAs($withoutContact)
        ->get("http://admin.support-console.test/admin/support-requests/{$request->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('detail.reporterContact', null));

    expect(AuditLogEntry::query()->where('action', 'support.reporter-contact.viewed')->count())->toBe(0);

    $withContact = supportConsoleUser($this->operator, roleName: 'Full Desk');

    $this->actingAs($withContact)
        ->get("http://admin.support-console.test/admin/support-requests/{$request->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('detail.reporterContact', 'reporter@example.test'));

    $entry = AuditLogEntry::query()->where('action', 'support.reporter-contact.viewed')->sole();

    expect($entry->subject_id)->toBe($request->id)
        ->and($entry->actor_user_id)->toBe($withContact->id)
        ->and($entry->context['kind'])->toBe('email');
});

it('names a signed-in reporter and links to the account for a reader who may open it (#658)', function (): void {
    $reporter = supportRecipient((string) $this->operator->getKey());
    $reporter->forceFill(['name' => 'Rita Reporter', 'username' => 'rita'])->save();

    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->byUser($reporter->id)->create();
    $url = "http://admin.support-console.test/admin/support-requests/{$request->id}";

    $withUsers = supportConsoleUser($this->operator, [
        'support.view-requests',
        'support.view-reporter-contact',
        'identity.view-users',
    ], 'Desk With Users');

    $this->actingAs($withUsers)->get($url)->assertOk()->assertInertia(fn ($page) => $page
        ->where('detail.reporterAccount.name', 'Rita Reporter')
        ->where('detail.reporterAccount.username', 'rita')
        ->where('detail.reporterAccount.url', "/admin/users/{$reporter->id}/edit"));

    $withoutUsers = supportConsoleUser($this->operator, [
        'support.view-requests',
        'support.view-reporter-contact',
    ], 'Desk Without Users');

    $this->actingAs($withoutUsers)->get($url)->assertOk()->assertInertia(fn ($page) => $page
        ->where('detail.reporterAccount.username', 'rita')
        ->where('detail.reporterAccount.url', null));

    // One disclosure per look, of the kind it always was.
    expect(AuditLogEntry::query()->where('action', 'support.reporter-contact.viewed')->pluck('context')->pluck('kind')->all())
        ->toBe(['account', 'account']);
});

it('tells a reader without the contact capability nothing about the account (#658)', function (): void {
    $reporter = supportRecipient((string) $this->operator->getKey());
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->byUser($reporter->id)->create();

    $reader = supportConsoleUser($this->operator, ['support.view-requests', 'identity.view-users'], 'No Contact');

    $this->actingAs($reader)
        ->get("http://admin.support-console.test/admin/support-requests/{$request->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('detail.reporterAccount', null)
            ->where('detail.reporterContact', null));

    expect(AuditLogEntry::query()->where('action', 'support.reporter-contact.viewed')->count())->toBe(0);
});

it('falls back to the bare id for an account that is gone (#658)', function (): void {
    $goneId = (string) Str::ulid();
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->byUser($goneId)->create();

    $this->actingAs(supportConsoleUser($this->operator))
        ->get("http://admin.support-console.test/admin/support-requests/{$request->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('detail.reporterAccount', null)
            ->where('detail.reporterContact', $goneId));
});

it('names no account beyond a brand reader\'s reach (#658)', function (): void {
    $outsider = User::factory()->create(['name' => 'Olaf Outside', 'username' => 'olaf']);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->byUser($outsider->id)->create();

    $reader = supportHolder((string) $this->brand->id, [
        'platform.access-admin',
        'support.view-requests',
        'support.view-reporter-contact',
        'identity.view-users',
    ], 'Brand Desk');

    $this->actingAs($reader)
        ->get("http://admin.support-console.test/admin/support-requests/{$request->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('detail.reporterAccount', null)
            ->where('detail.reporterContact', $outsider->id));
});

it('leaves a guest as their address (#658)', function (): void {
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->byGuest('guest@example.test')->create();

    $this->actingAs(supportConsoleUser($this->operator))
        ->get("http://admin.support-console.test/admin/support-requests/{$request->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('detail.reporterAccount', null)
            ->where('detail.reporterContact', 'guest@example.test'));
});

it('offers only the moves the transition table allows, and hides the controls without triage', function (): void {
    $request = SupportRequest::factory()
        ->filedOnBrand($this->brand->id)
        ->inState(SupportRequestState::Resolved)
        ->create();

    $readOnly = supportConsoleUser($this->operator, ['support.view-requests'], 'Read Only');

    $this->actingAs($readOnly)
        ->get("http://admin.support-console.test/admin/support-requests/{$request->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('canTriage', false)
            // Resolved has exactly one way back (§4.3).
            ->where('detail.allowedNext', ['in_progress']));
});

it('builds the logs deep link from both correlation ids, and none without a dashboard', function (): void {
    $admin = supportConsoleUser($this->operator);

    $request = SupportRequest::factory()
        ->filedOnBrand($this->brand->id)
        ->context(supportContextWithIds('page-01K5MZ6V4N8YQ', 'submit-01K5MZ6V4N'))
        ->create();

    // Unset by default: a link to nowhere is worse than no link, so the
    // console renders the ids without a button.
    $this->actingAs($admin)
        ->get("http://admin.support-console.test/admin/support-requests/{$request->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('detail.pageLogsUrl', null)
            ->where('detail.submitLogsUrl', null));

    config()->set('support.logs.correlation_url', 'https://logs.example.test/?q=:correlationId');

    $this->actingAs($admin)
        ->get("http://admin.support-console.test/admin/support-requests/{$request->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('detail.pageLogsUrl', 'https://logs.example.test/?q=page-01K5MZ6V4N8YQ')
            ->where('detail.submitLogsUrl', 'https://logs.example.test/?q=submit-01K5MZ6V4N'));

    // A template that forgot the placeholder would open the whole log
    // stream and look like it had filtered it.
    config()->set('support.logs.correlation_url', 'https://logs.example.test/');

    $this->actingAs($admin)
        ->get("http://admin.support-console.test/admin/support-requests/{$request->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('detail.pageLogsUrl', null));
});

it('offers the triage holders of the report brand as assignees', function (): void {
    $admin = supportConsoleUser($this->operator);

    $triage = supportHolder($this->brand->id, [Permission::TriageRequests->value], 'Brand Desk');
    supportHolder($this->brand->id, [Permission::ViewRequests->value], 'Brand Readers');

    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    $this->actingAs($admin)
        ->get("http://admin.support-console.test/admin/support-requests/{$request->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('assignees', fn ($assignees): bool => collect($assignees)->pluck('id')->all() === [$triage->id]));
});

it('names a current assignee who no longer holds triage as a former assignee', function (): void {
    $admin = supportConsoleUser($this->operator);
    $triage = supportHolder($this->brand->id, [Permission::TriageRequests->value], 'Brand Desk');
    $former = supportHolder($this->brand->id, [Permission::ViewRequests->value], 'Brand Readers');
    $former->forceFill(['name' => 'Grace Hopper'])->save();

    $assigned = SupportRequest::factory()->filedOnBrand($this->brand->id)->create(['assigned_to_user_id' => $former->id]);
    $open = SupportRequest::factory()->filedOnBrand($this->brand->id)->create(['assigned_to_user_id' => $triage->id]);

    $this->actingAs($admin)
        ->get("http://admin.support-console.test/admin/support-requests/{$assigned->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('assignees', fn ($assignees): bool => collect($assignees)->pluck('id')->all() === [$triage->id])
            ->where('formerAssignee.id', $former->id)
            ->where('formerAssignee.name', 'Grace Hopper'));

    $this->actingAs($admin)
        ->get("http://admin.support-console.test/admin/support-requests/{$open->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('formerAssignee', null));
});

it('shows the assignee name in the inbox and the detail', function (): void {
    $admin = supportConsoleUser($this->operator);
    $holder = supportHolder($this->brand->id, [Permission::TriageRequests->value], 'Brand Desk');
    $holder->forceFill(['name' => 'Ada Lovelace'])->save();

    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create(['assigned_to_user_id' => $holder->id]);
    SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    $this->actingAs($admin)
        ->get('http://admin.support-console.test/admin/support-requests')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('requests.data', fn ($rows): bool => collect($rows)->pluck('assignedToName')->filter()->values()->all() === ['Ada Lovelace']));

    $this->actingAs($admin)
        ->get("http://admin.support-console.test/admin/support-requests/{$request->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('detail.assignedToName', 'Ada Lovelace'));
});

it('filters the inbox by assignee: me, none and a person', function (): void {
    $admin = supportConsoleUser($this->operator);
    $other = supportHolder($this->brand->id, [Permission::TriageRequests->value], 'Brand Desk');

    $mine = SupportRequest::factory()->filedOnBrand($this->brand->id)->create(['assigned_to_user_id' => $admin->id]);
    $free = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $theirs = SupportRequest::factory()->filedOnBrand($this->brand->id)->create(['assigned_to_user_id' => $other->id]);

    $ids = fn (string $assignee): array => collect($this->actingAs($admin)
        ->get('http://admin.support-console.test/admin/support-requests?assignee='.$assignee)
        ->assertOk()
        ->viewData('page')['props']['requests']['data'])->pluck('id')->all();

    expect($ids('me'))->toBe([$mine->id])
        ->and($ids('none'))->toBe([$free->id])
        ->and($ids($other->id))->toBe([$theirs->id]);
});

it('names a deleted assignee as null and still offers it in the filter', function (): void {
    $admin = supportConsoleUser($this->operator);
    $gone = '01K5MZ6V4N8YQ2W3J7R9T1X0ZZ';

    SupportRequest::factory()->filedOnBrand($this->brand->id)->create(['assigned_to_user_id' => $gone]);

    $this->actingAs($admin)
        ->get('http://admin.support-console.test/admin/support-requests')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('requests.data.0.assignedToName', null)
            ->where('requests.data.0.assignedToUserId', $gone)
            ->where('assigneeOptions', fn ($options): bool => collect($options)->contains(fn ($option): bool => $option['id'] === $gone && $option['name'] === null)));
});

it('shows a brand user only their brand\'s reports and never a sibling\'s', function (): void {
    // #163: `SupportRequest` carries no `BelongsToBrand`, so the hatch does
    // not narrow it — the console scope does. A brand user sees reports
    // filed on their brand; a sibling brand's and the console's stay out,
    // and so does the sibling's name in the brand filter.
    $this->brand->forceFill(['name' => 'Brand A'])->save();
    $other = Brand::factory()->for($this->operator)->create(['name' => 'Brand B']);
    $mine = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $theirs = SupportRequest::factory()->filedOnBrand($other->id)->create();
    SupportRequest::factory()->create();
    $user = brandConsoleUser($this->brand, ['platform.access-admin', Permission::ViewRequests->value]);

    $this->actingAs($user)
        ->get('http://admin.support-console.test/admin/support-requests?brand=all')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('requests.data', fn ($rows): bool => collect($rows)->pluck('id')->all() === [$mine->id])
            ->where('brands', fn ($brands): bool => collect($brands)->pluck('name')->all() === ['Brand A']));

    $this->actingAs($user)
        ->get('http://admin.support-console.test/admin/support-requests/'.$mine->id)
        ->assertOk();

    $this->actingAs($user)
        ->get('http://admin.support-console.test/admin/support-requests/'.$theirs->id)
        ->assertNotFound();
});

it('defaults the inbox to the console selection and lets it deviate (#379)', function (): void {
    $admin = supportConsoleUser($this->operator);
    $other = Brand::factory()->for($this->operator)->create();

    SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    SupportRequest::factory()->filedOnBrand($other->id)->create();
    SupportRequest::factory()->create();
    $url = 'http://admin.support-console.test/admin/support-requests';
    $labels = fn ($rows) => collect($rows)->pluck('brandLabel')->sort()->values()->all();

    $this->actingAs($admin)->withSession([ConsoleSelection::SESSION_BRAND => $this->brand->id, ConsoleSelection::SESSION_EVENT => null]);

    $this->get($url)->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.brand', $this->brand->id)
            ->where('requests.data', fn ($rows) => $labels($rows) === [$this->brand->name]));
    $this->get($url.'?brand=all')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.brand', null)
            ->has('requests.data', 3));
    $this->get($url.'?brand='.$other->id)->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('requests.data', fn ($rows) => $labels($rows) === [$other->name]));
    // The console's own reports stay reachable through their option.
    $this->get($url.'?brand=console')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('requests.data', fn ($rows) => $labels($rows) === ['Console']));
});

it('does not offer a brand user the console filter, and shows them their own console report (#370)', function (): void {
    $other = Brand::factory()->for($this->operator)->create();
    $user = brandConsoleUser($this->brand, ['platform.access-admin', Permission::ViewRequests->value]);
    $operatorUser = supportConsoleUser($this->operator);

    $mine = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $ownConsole = SupportRequest::factory()->byUser($user->id)->create();
    $strangersConsole = SupportRequest::factory()->create();
    SupportRequest::factory()->filedOnBrand($other->id)->byUser($user->id)->create();
    $url = 'http://admin.support-console.test/admin/support-requests';

    $this->actingAs($user)->get($url)->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('offersConsoleFilter', false)
            ->where('requests.data', fn ($rows): bool => collect($rows)->pluck('id')->sort()->values()->all()
                === collect([$mine->id, $ownConsole->id])->sort()->values()->all()));

    // The `console` option asks for nothing a brand user may see beyond
    // their own report, and is not a known option for them.
    $this->actingAs($user)->get($url.'?brand=console')->assertOk()
        ->assertInertia(fn ($page) => $page->where('filters.brand', $this->brand->id));

    $this->actingAs($user)->get($url.'/'.$ownConsole->id)->assertOk();
    $this->actingAs($user)->get($url.'/'.$strangersConsole->id)->assertNotFound();

    $this->actingAs($operatorUser)->get($url)->assertOk()
        ->assertInertia(fn ($page) => $page->where('offersConsoleFilter', true));
});
