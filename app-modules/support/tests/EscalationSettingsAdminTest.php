<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Support\Enums\Permission;

beforeEach(function (): void {
    $this->operator = supportOperator('admin.escalation-settings.test');
    app(OperatorContext::class)->set($this->operator);
    $this->brand = Brand::factory()->for($this->operator)->create(['name' => 'Sxlan']);
    $this->url = 'http://admin.escalation-settings.test/admin/support/escalation';
    $this->manager = supportConsoleUser($this->operator, [
        Permission::ViewRequests->value, Permission::ManageEscalation->value,
    ], 'Escalation Manager');
    $this->a = supportEscalationDesk($this->brand->id, 'Desk A');
    $this->b = supportEscalationDesk($this->brand->id, 'Desk B');
});

it('answers 403 without the permission, on every route', function (): void {
    $plain = supportConsoleUser($this->operator, [Permission::ViewRequests->value, Permission::TriageRequests->value], 'Plain Desk');

    $this->actingAs($plain)->get($this->url)->assertForbidden();
    $this->actingAs($plain)->putJson($this->url, ['stages' => []])->assertForbidden();
    $this->actingAs($plain)->getJson($this->url.'/members?q=abc')->assertForbidden();
});

it('lists the stages with names and the per-brand access warning', function (): void {
    $noView = supportHolder($this->brand->id, [Permission::TriageRequests->value], 'Triage only');
    supportEscalationStage($this->operator->getKey(), 1, [$this->a->id]);
    supportEscalationStage($this->operator->getKey(), 2, [$noView->id, $ghost = (string) Str::ulid()], delay: 30);

    $this->actingAs($this->manager)->get($this->url)->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/support-escalation/Index')
        ->where('stages.0.members.0.name', $this->a->name)
        ->where('stages.0.members.0.lacksAccess', fn ($lacks): bool => ! in_array('Sxlan', collect($lacks)->all(), true))
        ->where('stages.1.delayMinutes', 30)
        ->where('stages.1.members', fn ($members): bool => collect($members)->contains(
            fn ($m): bool => $m['id'] === $noView->id && in_array('Sxlan', $m['lacksAccess'], true),
        ))
        ->where('stages.1.members', fn ($members): bool => collect($members)->contains(
            fn ($m): bool => $m['id'] === $ghost && $m['name'] === null,
        ))
        ->where('limits.maxStages', 10)
        ->where('limits.firstMinDelay', 0));
});

it('saves a list as a whole, keeps stage one\'s delay and night pause, and audits it', function (): void {
    supportEscalationStage($this->operator->getKey(), 1, [$this->b->id]);

    $this->actingAs($this->manager)->put($this->url, ['stages' => [
        ['delayMinutes' => 99, 'pauseAtNight' => true, 'userIds' => [$this->a->id]],
        ['delayMinutes' => 30, 'pauseAtNight' => true, 'userIds' => [$this->b->id, $this->a->id]],
        ['delayMinutes' => 240, 'pauseAtNight' => false, 'userIds' => [$this->b->id]],
    ]])->assertRedirect();

    $rows = DB::table('support_escalation_stages')->where('operator_id', $this->operator->getKey())->orderBy('position')->get();

    expect($rows->pluck('position')->all())->toBe([1, 2, 3])
        ->and($rows->pluck('delay_minutes')->all())->toBe([99, 30, 240])
        ->and($rows->pluck('pause_at_night')->map(fn ($v): bool => (bool) $v)->all())->toBe([true, true, false])
        ->and(DB::table('support_escalation_stage_members')->count())->toBe(4)
        ->and(AuditLogEntry::query()->where('action', 'support.escalation.saved')->count())->toBe(1);
});

it('accepts 0 for stage one and refuses it for a later stage', function (): void {
    $this->actingAs($this->manager)->put($this->url, ['stages' => [
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => [$this->a->id]],
    ]])->assertRedirect();

    $this->actingAs($this->manager)->putJson($this->url, ['stages' => [
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => [$this->a->id]],
        ['delayMinutes' => 0, 'pauseAtNight' => true, 'userIds' => [$this->a->id]],
    ]])->assertUnprocessable()->assertJsonValidationErrors('stages.1.delayMinutes');
});

it('refuses a stage one delay above a week', function (): void {
    $this->actingAs($this->manager)->putJson($this->url, ['stages' => [
        ['delayMinutes' => 10081, 'pauseAtNight' => false, 'userIds' => [$this->a->id]],
    ]])->assertUnprocessable()->assertJsonValidationErrors('stages.0.delayMinutes');
});

it('records the audit entry in the same transaction as the save', function (): void {
    $this->actingAs($this->manager)->put($this->url, ['stages' => [
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => [$this->a->id]],
    ]])->assertRedirect();

    $entry = AuditLogEntry::query()->where('action', 'support.escalation.saved')->firstOrFail();

    expect($entry->subject_id)->toBe((string) $this->operator->getKey())
        ->and($entry->context['stages'])->toBe(1);
});

it('reorders by saving the new order', function (): void {
    $this->actingAs($this->manager)->put($this->url, ['stages' => [
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => [$this->a->id]],
        ['delayMinutes' => 30, 'pauseAtNight' => true, 'userIds' => [$this->b->id]],
    ]])->assertRedirect();
    $this->actingAs($this->manager)->put($this->url, ['stages' => [
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => [$this->b->id]],
        ['delayMinutes' => 30, 'pauseAtNight' => true, 'userIds' => [$this->a->id]],
    ]])->assertRedirect();

    $first = DB::table('support_escalation_stages')->where('position', 1)->value('id');

    expect(DB::table('support_escalation_stage_members')->where('stage_id', $first)->value('user_id'))->toBe($this->b->id);
});

it('empties the list (back to the fallback) when saved with no stages', function (): void {
    supportEscalationStage($this->operator->getKey(), 1, [$this->a->id]);

    $this->actingAs($this->manager)->put($this->url, ['stages' => []])->assertRedirect();

    expect(DB::table('support_escalation_stages')->count())->toBe(0);
});

it('refuses a delay below the range and keeps the previous list', function (): void {
    supportEscalationStage($this->operator->getKey(), 1, [$this->a->id]);

    $this->actingAs($this->manager)->putJson($this->url, ['stages' => [
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => [$this->a->id]],
        ['delayMinutes' => 4, 'pauseAtNight' => true, 'userIds' => [$this->a->id]],
    ]])->assertUnprocessable()->assertJsonValidationErrors('stages.1.delayMinutes');

    expect(DB::table('support_escalation_stages')->count())->toBe(1);
});

it('refuses a delay above the range and keeps the previous list', function (): void {
    supportEscalationStage($this->operator->getKey(), 1, [$this->a->id]);

    $this->actingAs($this->manager)->putJson($this->url, ['stages' => [
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => [$this->a->id]],
        ['delayMinutes' => 10081, 'pauseAtNight' => true, 'userIds' => [$this->a->id]],
    ]])->assertUnprocessable()->assertJsonValidationErrors('stages.1.delayMinutes');

    expect(DB::table('support_escalation_stages')->count())->toBe(1);
});

it('refuses a stage without people and keeps the previous list', function (): void {
    supportEscalationStage($this->operator->getKey(), 1, [$this->a->id]);

    $this->actingAs($this->manager)->putJson($this->url, ['stages' => [
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => []],
    ]])->assertUnprocessable()->assertJsonValidationErrors('stages.0.userIds');

    expect(DB::table('support_escalation_stages')->count())->toBe(1);
});

it('refuses an id that is not a known account and keeps the previous list', function (): void {
    supportEscalationStage($this->operator->getKey(), 1, [$this->a->id]);

    $this->actingAs($this->manager)->putJson($this->url, ['stages' => [
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => [(string) Str::ulid()]],
    ]])->assertUnprocessable()->assertJsonValidationErrors('stages.0.userIds');

    expect(DB::table('support_escalation_stages')->count())->toBe(1);
});

it('refuses more than ten stages and keeps the previous list', function (): void {
    supportEscalationStage($this->operator->getKey(), 1, [$this->a->id]);

    $stages = array_map(
        fn (int $i): array => ['delayMinutes' => $i === 0 ? 0 : 30, 'pauseAtNight' => false, 'userIds' => [$this->a->id]],
        range(0, 10),
    );

    $this->actingAs($this->manager)->putJson($this->url, ['stages' => $stages])
        ->assertUnprocessable()->assertJsonValidationErrors('stages');

    expect(DB::table('support_escalation_stages')->count())->toBe(1);
});

it('searches accounts for the member picker', function (): void {
    $this->actingAs($this->manager)->getJson($this->url.'/members?q='.substr($this->a->email, 0, 6))
        ->assertOk()->assertJsonStructure(['users' => [['id', 'name', 'email', 'username']]])
        ->assertJsonPath('users.0.username', fn ($username) => is_string($username) && $username !== '');
});

it('tells the picker which places a hit cannot open', function (): void {
    $noView = supportHolder($this->brand->id, [Permission::TriageRequests->value], 'Triage only');

    $users = $this->actingAs($this->manager)->getJson($this->url.'/members?q='.substr($noView->email, 0, 8))
        ->assertOk()->assertJsonStructure(['users' => [['id', 'name', 'email', 'lacksAccess']]])->json('users');
    $hit = collect($users)->firstWhere('id', $noView->id);

    expect($hit['lacksAccess'])->toContain('Sxlan');

    $desk = collect($this->actingAs($this->manager)->getJson($this->url.'/members?q='.substr($this->a->email, 0, 8))->json('users'))
        ->firstWhere('id', $this->a->id);

    expect($desk['lacksAccess'])->not->toContain('Sxlan');
});

it('adds an Escalation entry to the console navigation for the permission only', function (): void {
    $entry = app(NavigationRegistry::class)->all()->first(fn (NavigationItem $item): bool => $item->url === '/admin/support/escalation');

    expect($entry)->not->toBeNull()
        ->and($entry->permission)->toBe('support.manage-escalation')
        ->and($entry->area)->toBe(NavigationItem::AREA_ADMIN);
});

it('keeps the capability out of brand roles', function (): void {
    expect(Permission::operatorOnly())->toBe([Permission::ManageEscalation]);
});

it('lists the groups with member names, deleted accounts and the access warning', function (): void {
    $noView = supportHolder($this->brand->id, [Permission::TriageRequests->value], 'Triage only');
    supportEscalationGroup($this->operator->getKey(), 'Technik', [$this->a->id, $noView->id, $ghost = (string) Str::ulid()]);

    $this->actingAs($this->manager)->get($this->url)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('groups.0.name', 'Technik')
        ->where('groups.0.members', fn ($members): bool => collect($members)->contains(fn ($m): bool => $m['id'] === $this->a->id && $m['name'] === $this->a->name))
        ->where('groups.0.members', fn ($members): bool => collect($members)->contains(fn ($m): bool => $m['id'] === $ghost && $m['name'] === null))
        ->where('groups.0.members', fn ($members): bool => collect($members)->contains(
            fn ($m): bool => $m['id'] === $noView->id && in_array('Sxlan', $m['lacksAccess'], true),
        )));
});
