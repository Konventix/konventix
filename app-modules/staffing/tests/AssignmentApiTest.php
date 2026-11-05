<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Konventix\Admission\Models\Admission;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Staffing\Actions\CancelShift;
use Konventix\Staffing\Actions\ClaimShiftRole;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Events\AssignmentAccepted;
use Konventix\Staffing\Events\AssignmentReleased;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\StafferMembership;
use Konventix\Staffing\Models\StafferProfile;

/**
 * The roster and the assignments of an event through the token API (#659):
 * who is on which shift, who can be put there, and a lead's assign, confirm,
 * decline and release over the console's Actions. Helper names are prefixed
 * `staffingApi`.
 */
it('lists who is on which shift, with names and handles but no address', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $member] = staffingApiWorld();
    $made = staffingApiPublishedShift($event);
    $assignment = app(ClaimShiftRole::class)->handle($made['role'], $member);

    $response = $this->getJson(staffingApiPath($event, 'roster'), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('meta.count', 1)
        ->assertJsonPath('data.0.id', $made['shift']->id)
        ->assertJsonPath('data.0.roles.0.people.0.assignmentId', $assignment->id)
        ->assertJsonPath('data.0.roles.0.people.0.userId', $member)
        ->assertJsonPath('data.0.roles.0.people.0.displayName', 'Mia Crew')
        ->assertJsonPath('data.0.roles.0.people.0.username', 'mia')
        ->assertJsonPath('data.0.roles.0.people.0.state', 'accepted');

    expect($response->getContent())->not->toContain('mia@example.test')
        ->and(array_keys($response->json('data.0.roles.0.people.0')))->toBe(['assignmentId', 'userId', 'displayName', 'username', 'state']);
});

it('shows an offer on an approval team as offered, and a cancelled shift empty', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $member] = staffingApiWorld();
    $made = staffingApiPublishedShift($event, requiresApproval: true);
    app(ClaimShiftRole::class)->handle($made['role'], $member);

    $this->getJson(staffingApiPath($event, 'roster?state=published'), apiHeaders($secret))
        ->assertJsonPath('data.0.roles.0.people.0.state', 'offered')
        ->assertJsonPath('data.0.coverage', 'gap');

    app(CancelShift::class)->handle($made['shift'], null);

    $this->getJson(staffingApiPath($event, 'roster'), apiHeaders($secret))
        ->assertJsonPath('data.0.coverage', 'cancelled')
        ->assertJsonPath('data.0.roles.0.people', []);
});

it('refuses the roster without view-roster', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld(['staffing.manage-assignments']);

    $this->getJson(staffingApiPath($event, 'roster'), apiHeaders($secret))->assertForbidden();
});

it('searches the members who can be assigned by name, handle or e-mail, and never returns the address', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $member] = staffingApiWorld();
    $headers = apiHeaders($secret);

    foreach (['Mia', 'mia', 'mia@example'] as $term) {
        $response = $this->getJson(staffingApiPath($event, 'members?search='.$term), $headers)
            ->assertOk()->assertJsonPath('data.0.userId', $member)->assertJsonPath('data.0.displayName', 'Mia Crew')->assertJsonPath('data.0.username', 'mia');

        expect($response->getContent())->not->toContain('mia@example.test');
    }

    $this->getJson(staffingApiPath($event, 'members?search=nobody'), $headers)->assertOk()->assertJsonPath('data', []);
    $this->getJson(staffingApiPath($event, 'members'), $headers)->assertStatus(422)->assertJsonValidationErrors('search');
});

it('does not offer the members of another brand', function (): void {
    ['secret' => $secret, 'event' => $event, 'brand' => $brand] = staffingApiWorld();
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->set($other);
    $stranger = (string) Str::ulid();
    StafferProfile::query()->create(['id' => $stranger, 'display_name' => 'Mia Stranger', 'username' => 'mia2', 'email' => 'x@example.test']);
    StafferMembership::query()->create(['user_id' => $stranger]);
    app(BrandContext::class)->set($brand);

    $this->getJson(staffingApiPath($event, 'members?search=mia'), apiHeaders($secret))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonMissing(['userId' => $stranger]);
});

it('refuses the member search without manage-assignments', function (): void {
    ['secret' => $secret, 'event' => $event] = staffingApiWorld(['staffing.view-roster']);

    $this->getJson(staffingApiPath($event, 'members?search=mia'), apiHeaders($secret))->assertForbidden();
});

it('assigns a member outright, issues the crew badge, and audits the token', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $member] = staffingApiWorld();
    $made = staffingApiPublishedShift($event, requiresApproval: true);

    $this->postJson(staffingApiPath($event, "roles/{$made['role']->id}/assign"), ['userId' => $member], apiHeaders($secret))
        ->assertCreated()
        ->assertJsonPath('data.userId', $member)
        ->assertJsonPath('data.state', 'accepted')
        ->assertJsonPath('data.shiftRoleId', $made['role']->id);

    $assignment = Assignment::withoutBrandScope()->sole();
    // A token is no user: nobody is recorded as the placing lead, the audit names the token.
    expect($assignment->assigned_by_user_id)->toBeNull()
        ->and(Admission::withoutBrandScope()->crew()->where('holder_user_id', $assignment->user_id)->exists())->toBeTrue();

    $entry = DB::table('audit_log_entries')->where('action', 'staffing.assigned')->sole();
    expect($entry->subject_id)->toBe($assignment->id)->and($entry->actor_type)->toBe('api_token');
});

it('refuses to assign a stranger, a full role, an unpublished shift and a second slot', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $member] = staffingApiWorld();
    $made = staffingApiPublishedShift($event);
    $headers = apiHeaders($secret);
    $assign = fn (string $roleId, string $userId) => $this->postJson(staffingApiPath($event, "roles/{$roleId}/assign"), ['userId' => $userId], $headers);

    $assign($made['role']->id, (string) Str::ulid())->assertStatus(422)->assertJsonValidationErrors('userId');
    $this->postJson(staffingApiPath($event, "roles/{$made['role']->id}/assign"), [], $headers)->assertStatus(422)->assertJsonValidationErrors('userId');

    $assign($made['role']->id, $member)->assertCreated();
    $assign($made['role']->id, $member)->assertStatus(422)->assertJsonValidationErrors('userId');

    $second = (string) Str::ulid();
    StafferProfile::query()->create(['id' => $second, 'display_name' => 'Zed', 'username' => 'zed', 'email' => 'z@example.test']);
    StafferMembership::query()->create(['user_id' => $second]);
    $third = (string) Str::ulid();
    StafferProfile::query()->create(['id' => $third, 'display_name' => 'Yan', 'username' => 'yan', 'email' => 'y@example.test']);
    StafferMembership::query()->create(['user_id' => $third]);
    $assign($made['role']->id, $second)->assertCreated();
    $assign($made['role']->id, $third)->assertStatus(422)->assertJsonValidationErrors('userId');

    expect(Assignment::withoutBrandScope()->count())->toBe(2);
});

it('confirms and declines an offer on an approval team', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $member] = staffingApiWorld();
    $made = staffingApiPublishedShift($event, requiresApproval: true);
    $offer = app(ClaimShiftRole::class)->handle($made['role'], $member);
    $headers = apiHeaders($secret);

    $this->postJson(staffingApiPath($event, "assignments/{$offer->id}/confirm"), [], $headers)->assertOk()->assertJsonPath('data.state', 'accepted');
    $this->postJson(staffingApiPath($event, "assignments/{$offer->id}/confirm"), [], $headers)->assertOk()->assertJsonPath('data.state', 'accepted');
    // An accepted assignment is released, not declined.
    $this->postJson(staffingApiPath($event, "assignments/{$offer->id}/decline"), [], $headers)->assertStatus(422)->assertJsonValidationErrors('assignment');

    expect(staffingApiAudited())->toContain('staffing.confirmed');

    $other = (string) Str::ulid();
    StafferProfile::query()->create(['id' => $other, 'display_name' => 'Zed', 'username' => 'zed', 'email' => 'z@example.test']);
    StafferMembership::query()->create(['user_id' => $other]);
    $second = app(ClaimShiftRole::class)->handle($made['role'], $other);

    $this->postJson(staffingApiPath($event, "assignments/{$second->id}/decline"), [], $headers)->assertOk()->assertJsonPath('data.state', 'declined');
    $this->postJson(staffingApiPath($event, "assignments/{$second->id}/confirm"), [], $headers)->assertStatus(422)->assertJsonValidationErrors('assignment');
    expect(staffingApiAudited())->toContain('staffing.declined');
});

it('releases an assignment, revokes the badge, and answers a second release with no change', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $member] = staffingApiWorld();
    $made = staffingApiPublishedShift($event);
    $held = app(ClaimShiftRole::class)->handle($made['role'], $member);
    $headers = apiHeaders($secret);

    $this->postJson(staffingApiPath($event, "assignments/{$held->id}/release"), [], $headers)->assertOk()->assertJsonPath('data.state', 'released');
    $this->postJson(staffingApiPath($event, "assignments/{$held->id}/release"), [], $headers)->assertOk()->assertJsonPath('data.state', 'released');

    expect(array_count_values(staffingApiAudited())['staffing.released'])->toBe(1)
        ->and(Admission::withoutBrandScope()->crew()->where('holder_user_id', $held->user_id)->sole()->state->value)->toBe('revoked');
});

it('refuses every assignment write without manage-assignments', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $member] = staffingApiWorld(['staffing.view-roster']);
    $made = staffingApiPublishedShift($event, requiresApproval: true);
    $offer = app(ClaimShiftRole::class)->handle($made['role'], $member);
    $headers = apiHeaders($secret);

    $this->postJson(staffingApiPath($event, "roles/{$made['role']->id}/assign"), ['userId' => $member], $headers)->assertForbidden();
    foreach (['confirm', 'decline', 'release'] as $verb) {
        $this->postJson(staffingApiPath($event, "assignments/{$offer->id}/{$verb}"), [], $headers)->assertForbidden();
    }

    expect($offer->fresh()->state)->toBe(AssignmentState::Offered);
});

it('answers 404 for a role or assignment of another event or brand', function (): void {
    ['secret' => $secret, 'event' => $event, 'brand' => $brand, 'member' => $member] = staffingApiWorld();
    $headers = apiHeaders($secret);
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->set($other);
    $this->activateModule('staffing', $other);
    $foreign = staffingApiPublishedShift(staffingPublishedEvent($other));
    $held = app(ClaimShiftRole::class)->handle($foreign['role'], (string) Str::ulid());
    app(BrandContext::class)->set($brand);

    $this->postJson(staffingApiPath($event, "roles/{$foreign['role']->id}/assign"), ['userId' => $member], $headers)->assertNotFound();
    foreach (['confirm', 'decline', 'release'] as $verb) {
        $this->postJson(staffingApiPath($event, "assignments/{$held->id}/{$verb}"), [], $headers)->assertNotFound();
    }

    expect($held->fresh()->state)->toBe(AssignmentState::Accepted);
});

it('assigns nothing and announces nothing on a dry run', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $member] = staffingApiWorld();
    $made = staffingApiPublishedShift($event);
    $before = staffingApiAudited();
    Event::fake([AssignmentAccepted::class, AssignmentReleased::class]);

    $this->postJson(staffingApiPath($event, "roles/{$made['role']->id}/assign?dryRun=true"), ['userId' => $member], apiHeaders($secret))
        ->assertCreated()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.state', 'accepted');

    expect(Assignment::withoutBrandScope()->count())->toBe(0)
        ->and(Admission::withoutBrandScope()->count())->toBe(0)
        ->and(staffingApiAudited())->toBe($before);
    Event::assertNotDispatched(AssignmentAccepted::class);
});

it('sends no mail and no notification for any assignment write, as in the console', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $member] = staffingApiWorld();
    $made = staffingApiPublishedShift($event, requiresApproval: true);
    $headers = apiHeaders($secret);
    Mail::fake();
    Notification::fake();

    $assigned = $this->postJson(staffingApiPath($event, "roles/{$made['role']->id}/assign"), ['userId' => $member], $headers)->assertCreated()->json('data.id');
    $this->postJson(staffingApiPath($event, "assignments/{$assigned}/release"), [], $headers)->assertOk();
    $this->postJson(staffingApiPath($event, "shifts/{$made['shift']->id}/cancel"), [], $headers)->assertOk();

    Mail::assertNothingOutgoing();
    Notification::assertNothingSent();
    expect(DB::table('messaging_messages')->count())->toBe(0);
});
