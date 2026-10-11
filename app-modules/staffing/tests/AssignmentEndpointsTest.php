<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Staffing\Actions\ClaimShiftRole;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Actions\PublishShift;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Events\AssignmentAccepted;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\StafferMembership;
use Konventix\Staffing\Models\StafferProfile;

/**
 * The console's assignment writes (#130, design §4.4–4.5): a lead places,
 * confirms, declines and releases; a helper takes a slot and gives it back;
 * the member search behind the lead's picker.
 */
it('lets a lead assign a person outright on an approval team', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $lead] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $role = staffingPublishedRole($summary, requiresApproval: true);
    $person = (string) Str::ulid();
    StafferMembership::query()->create(['user_id' => $person]);

    $this->actingAs($lead)->post("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/roles/{$role->id}/assign", ['userId' => $person])
        ->assertRedirect()->assertSessionHasNoErrors();

    $assignment = Assignment::withoutBrandScope()->where('user_id', $person)->sole();
    expect($assignment->state)->toBe(AssignmentState::Accepted)
        ->and($assignment->assigned_by_user_id)->toBe($lead->getKey());
});

it('refuses to assign onto a full role', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $lead] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $role = staffingPublishedRole($summary, headcount: 1);
    app(ClaimShiftRole::class)->handle($role, (string) Str::ulid());
    $person = (string) Str::ulid();
    StafferMembership::query()->create(['user_id' => $person]);

    $this->actingAs($lead)->post("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/roles/{$role->id}/assign", ['userId' => $person])
        ->assertSessionHasErrors('userId');
    expect(Assignment::withoutBrandScope()->count())->toBe(1);
});

it('refuses to assign someone who is not a member of the brand', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $lead] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $role = staffingPublishedRole($summary);
    $stranger = (string) Str::ulid();
    // A member of another brand only: still not assignable here.
    $foreign = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'nm-foreign']);
    (new StafferMembership(['user_id' => $stranger]))->forceFill(['brand_id' => $foreign->getKey()])->save();
    Event::fake([AssignmentAccepted::class]);

    $this->actingAs($lead)->post("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/roles/{$role->id}/assign", ['userId' => $stranger])
        ->assertSessionHasErrors(['userId' => __('That person is not a member of this brand.')]);

    expect(Assignment::withoutBrandScope()->count())->toBe(0);
    Event::assertNotDispatched(AssignmentAccepted::class);
});

it('lets a helper take a slot: accepted on an open team, offered on an approval team', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator] = staffingConsoleOperator($brand);
    $helper = brandConsoleUser($brand, ['platform.access-admin', 'staffing.view-roster', 'staffing.claim-own-shifts']);
    $summary = staffingSummary();
    $open = staffingPublishedRole($summary);
    $gated = staffingPublishedRole($summary, requiresApproval: true);
    $base = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/roles";

    $this->actingAs($helper)->post("{$base}/{$open->id}/take")->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($helper)->post("{$base}/{$gated->id}/take")->assertRedirect()->assertSessionHasNoErrors();

    expect(Assignment::withoutBrandScope()->where('shift_role_id', $open->id)->sole()->state)->toBe(AssignmentState::Accepted)
        ->and(Assignment::withoutBrandScope()->where('shift_role_id', $gated->id)->sole()->state)->toBe(AssignmentState::Offered);

    $this->actingAs($helper)->post("{$base}/{$open->id}/take")->assertSessionHasErrors('role');
});

it('lets a lead confirm and decline offers and release an accepted assignment', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $lead] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $role = staffingPublishedRole($summary, requiresApproval: true, headcount: 3);
    $confirmed = app(ClaimShiftRole::class)->handle($role, (string) Str::ulid());
    $declined = app(ClaimShiftRole::class)->handle($role, (string) Str::ulid());
    $base = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/assignments";

    $this->actingAs($lead)->post("{$base}/{$confirmed->id}/confirm")->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($lead)->post("{$base}/{$declined->id}/decline")->assertRedirect()->assertSessionHasNoErrors();
    expect($confirmed->refresh()->state)->toBe(AssignmentState::Accepted)
        ->and($declined->refresh()->state)->toBe(AssignmentState::Declined);

    $this->actingAs($lead)->post("{$base}/{$declined->id}/confirm")->assertSessionHasErrors('assignment');

    $this->actingAs($lead)->post("{$base}/{$confirmed->id}/release")->assertRedirect()->assertSessionHasNoErrors();
    expect($confirmed->refresh()->state)->toBe(AssignmentState::Released);
});

it('lets only the holder give a shift back', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $lead] = staffingConsoleOperator($brand);
    $helper = brandConsoleUser($brand, ['platform.access-admin', 'staffing.view-roster', 'staffing.claim-own-shifts']);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id)));
    $assignment = app(ClaimShiftRole::class)->handle($shift->shiftRoles()->firstOrFail(), $helper->getKey());
    $url = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/assignments/{$assignment->id}/give-back";

    $this->actingAs($lead)->post($url)->assertForbidden();
    $this->actingAs($helper)->post($url)->assertRedirect();
    expect($assignment->refresh()->state)->toBe(AssignmentState::Released);
});

it('take refuses an event outside the active brand', function (): void {
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.staffing.test'])->save();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'st-a']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'st-b']);
    $this->activateModule('staffing', $a);
    $this->activateModule('staffing', $b);
    $this->withBrand($a);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id)));
    $role = $shift->shiftRoles()->firstOrFail();
    $helper = brandConsoleUser($a, ['platform.access-admin', 'staffing.view-roster', 'staffing.claim-own-shifts']);
    brandConsoleUser($b, ['platform.access-admin', 'staffing.view-roster', 'staffing.claim-own-shifts'], $helper);

    $this->actingAs($helper)
        ->withSession([ConsoleSelection::SESSION_BRAND => $b->getKey()])
        ->post("http://admin.staffing.test/admin/events/{$summary->event_id}/staffing/roles/{$role->id}/take")
        ->assertNotFound();
    expect(Assignment::withoutBrandScope()->count())->toBe(0);
});

it('404s for an assignment of another event of the same brand', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $lead] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $other = staffingSummary();
    $role = staffingPublishedRole($other);
    $assignment = app(ClaimShiftRole::class)->handle($role, (string) Str::ulid());
    $base = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing";

    $this->actingAs($lead)->post("{$base}/roles/{$role->id}/assign", ['userId' => (string) Str::ulid()])->assertNotFound();
    $this->actingAs($lead)->post("{$base}/assignments/{$assignment->id}/release")->assertNotFound();
    expect($assignment->refresh()->state)->toBe(AssignmentState::Accepted);
});

it('searches only the brand\'s members and never returns their email', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $lead] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $member = StafferProfile::query()->create(['id' => (string) Str::ulid(), 'display_name' => 'Ada Lovelace', 'username' => 'ada', 'email' => 'ada@example.test']);
    $byEmail = StafferProfile::query()->create(['id' => (string) Str::ulid(), 'display_name' => 'Grace', 'username' => 'grace', 'email' => 'adamant@example.test']);
    $stranger = StafferProfile::query()->create(['id' => (string) Str::ulid(), 'display_name' => 'Adam Stranger', 'username' => 'adam', 'email' => 'adam@example.test']);
    foreach ([$member, $byEmail] as $profile) {
        (new StafferMembership(['user_id' => $profile->id]))->forceFill(['brand_id' => $brand->getKey()])->save();
    }
    $foreign = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'ms-foreign']);
    (new StafferMembership(['user_id' => $stranger->id]))->forceFill(['brand_id' => $foreign->getKey()])->save();

    $this->actingAs($lead)->getJson("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/members?search=ada")
        ->assertOk()
        ->assertExactJson([
            ['userId' => $member->id, 'displayName' => 'Ada Lovelace', 'username' => 'ada'],
            ['userId' => $byEmail->id, 'displayName' => 'Grace', 'username' => 'grace'],
        ]);
});

// The pre-check reads the offer outside the lock. A decline that lands
// between it and the Action's lock is answered on `assignment`, not a 500.
it('answers a confirm that loses the race to a decline with an assignment error', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $lead] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $offer = app(ClaimShiftRole::class)->handle(staffingPublishedRole($summary, requiresApproval: true), (string) Str::ulid());
    $raced = false;

    // Fires once the Action has locked the shift — after the controller's
    // pre-check — and settles the offer the way a concurrent decline would.
    DB::listen(function (QueryExecuted $query) use ($offer, &$raced): void {
        if (! $raced && str_contains($query->sql, 'for update') && str_contains($query->sql, '"shifts"')) {
            $raced = true;
            DB::table('assignments')->where('id', $offer->id)->update(['state' => AssignmentState::Declined->value]);
        }
    });

    $this->actingAs($lead)->post("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/assignments/{$offer->id}/confirm")
        ->assertRedirect()
        ->assertSessionHasErrors(['assignment' => __('This request is no longer open.')]);

    // The simulated decline ran inside the Action's transaction and rolled
    // back with it; what matters is that nobody was confirmed.
    expect($raced)->toBeTrue()
        ->and($offer->refresh()->state)->not->toBe(AssignmentState::Accepted);
});

it('words a double placement as being about the other person, and a second release as already done', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $lead] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $role = staffingPublishedRole($summary, headcount: 3);
    $person = (string) Str::ulid();
    StafferMembership::query()->create(['user_id' => $person]);
    $base = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing";

    $this->actingAs($lead)->post("{$base}/roles/{$role->id}/assign", ['userId' => $person])->assertSessionHasNoErrors();
    $this->actingAs($lead)->post("{$base}/roles/{$role->id}/assign", ['userId' => $person])
        ->assertSessionHasErrors(['userId' => __('That person already holds a slot on this shift.')]);

    $assignment = Assignment::withoutBrandScope()->where('user_id', $person)->sole();
    $first = $this->actingAs($lead)->post("{$base}/assignments/{$assignment->id}/release");
    $released = json_encode($first->getSession()->get('inertia.flash_data'));
    $second = $this->actingAs($lead)->post("{$base}/assignments/{$assignment->id}/release");

    expect($released)->toContain('Released.')
        ->and(json_encode($second->getSession()->get('inertia.flash_data')))->toContain('already released');
});

it('treats % and _ in the member search as literal characters', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $lead] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $plain = StafferProfile::query()->create(['id' => (string) Str::ulid(), 'display_name' => 'Ada', 'username' => 'ada', 'email' => 'ada@example.test']);
    $odd = StafferProfile::query()->create(['id' => (string) Str::ulid(), 'display_name' => '100% Crew', 'username' => 'a_b', 'email' => 'odd@example.test']);
    foreach ([$plain, $odd] as $profile) {
        (new StafferMembership(['user_id' => $profile->id]))->forceFill(['brand_id' => $brand->getKey()])->save();
    }
    $url = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/members";

    $ids = fn (string $term): array => collect($this->actingAs($lead)->getJson($url.'?search='.urlencode($term))->assertOk()->json())->pluck('userId')->all();

    expect($ids('%'))->toBe([$odd->id])
        ->and($ids('_'))->toBe([$odd->id])
        ->and($ids('a_b'))->toBe([$odd->id])
        ->and($ids('\\'))->toBe([]);
});

it('lets a holder give a shift back only while they hold the claim capability', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator] = staffingConsoleOperator($brand);
    $viewerOnly = brandConsoleUser($brand, ['platform.access-admin', 'staffing.view-roster']);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id)));
    $assignment = app(ClaimShiftRole::class)->handle($shift->shiftRoles()->firstOrFail(), $viewerOnly->getKey());
    $url = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/assignments/{$assignment->id}/give-back";

    $this->actingAs($viewerOnly)->post($url)->assertForbidden();

    expect($assignment->refresh()->state)->toBe(AssignmentState::Accepted);
});
