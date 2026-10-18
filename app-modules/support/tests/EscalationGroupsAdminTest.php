<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Support\Actions\DeleteEscalationGroup;
use Konventix\Support\Actions\UpdateEscalationGroup;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Models\SupportEscalationGroup;
use Konventix\Support\Queries\EscalationGroupsQuery;

beforeEach(function (): void {
    $this->operator = supportOperator('admin.escalation-groups.test');
    app(OperatorContext::class)->set($this->operator);
    $this->brand = Brand::factory()->for($this->operator)->create(['name' => 'Sxlan']);
    $this->url = 'http://admin.escalation-groups.test/admin/support/escalation/groups';
    $this->manager = supportConsoleUser($this->operator, [
        Permission::ViewRequests->value, Permission::ManageEscalation->value,
    ], 'Escalation Manager');
    $this->a = supportEscalationDesk($this->brand->id, 'Desk A');
    $this->b = supportEscalationDesk($this->brand->id, 'Desk B');
});

it('logs the refusal of a group create', function (): void {
    Log::spy();
    $plain = supportConsoleUser($this->operator, [Permission::ViewRequests->value], 'Plain Desk');

    $this->actingAs($plain)->postJson($this->url, [])->assertForbidden();

    assertAuthorizationDeniedLogged(EscalationGroupsQuery::class);
});

it('answers 403 without the permission, on every group route', function (): void {
    $plain = supportConsoleUser($this->operator, [Permission::ViewRequests->value, Permission::TriageRequests->value], 'Plain Desk');
    $group = supportEscalationGroup($this->operator->getKey(), 'Technik');

    $this->actingAs($plain)->postJson($this->url, ['name' => 'X', 'userIds' => []])->assertForbidden();
    $this->actingAs($plain)->putJson($this->url.'/'.$group->id, ['name' => 'X', 'userIds' => []])->assertForbidden();
    $this->actingAs($plain)->deleteJson($this->url.'/'.$group->id)->assertForbidden();
});

it('creates a group with members and audits it', function (): void {
    $this->actingAs($this->manager)->post($this->url, ['name' => 'Technik', 'userIds' => [$this->a->id, $this->b->id]])->assertRedirect();

    $group = SupportEscalationGroup::query()->where('name', 'Technik')->firstOrFail();
    $entry = AuditLogEntry::query()->where('action', 'support.escalation-group.created')->sole();

    expect($group->operator_id)->toBe((string) $this->operator->getKey())
        ->and(DB::table('support_escalation_group_members')->where('group_id', $group->id)->pluck('user_id')->all())
        ->toEqualCanonicalizing([$this->a->id, $this->b->id])
        ->and($entry->subject_id)->toBe($group->id)
        ->and($entry->context['members'])->toBe(2)
        ->and(json_encode($entry->context))->not->toContain($this->a->id);
});

it('refuses a name the operator already uses, whatever the case', function (): void {
    supportEscalationGroup($this->operator->getKey(), 'Technik');
    supportEscalationGroup((string) Str::ulid(), 'Orga');

    $this->actingAs($this->manager)->postJson($this->url, ['name' => 'technik ', 'userIds' => []])
        ->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->actingAs($this->manager)->postJson($this->url, ['name' => 'Orga', 'userIds' => []])->assertRedirect();

    expect(SupportEscalationGroup::query()->where('operator_id', $this->operator->getKey())->count())->toBe(2);
});

it('refuses an id that is not a known account', function (): void {
    $this->actingAs($this->manager)->postJson($this->url, ['name' => 'Technik', 'userIds' => [(string) Str::ulid()]])
        ->assertUnprocessable()->assertJsonValidationErrors('userIds');

    expect(SupportEscalationGroup::query()->count())->toBe(0);
});

it('renames a group and replaces its members', function (): void {
    $group = supportEscalationGroup($this->operator->getKey(), 'Technik', [$this->a->id]);

    $this->actingAs($this->manager)->put($this->url.'/'.$group->id, ['name' => 'Technik 2', 'userIds' => [$this->b->id]])->assertRedirect();

    expect($group->refresh()->name)->toBe('Technik 2')
        ->and(DB::table('support_escalation_group_members')->where('group_id', $group->id)->pluck('user_id')->all())->toBe([$this->b->id])
        ->and(AuditLogEntry::query()->where('action', 'support.escalation-group.updated')->count())->toBe(1);
});

it('deletes a group, drops it from the stages that used it and keeps those stages', function (): void {
    $stage = supportEscalationStage($this->operator->getKey(), 1, []);
    $group = supportEscalationGroup($this->operator->getKey(), 'Technik', [$this->a->id]);
    DB::table('support_escalation_stage_groups')->insert(['stage_id' => $stage->getKey(), 'group_id' => $group->getKey()]);

    $this->actingAs($this->manager)->delete($this->url.'/'.$group->id)->assertRedirect();

    $entry = AuditLogEntry::query()->where('action', 'support.escalation-group.deleted')->sole();

    expect(SupportEscalationGroup::query()->count())->toBe(0)
        ->and(DB::table('support_escalation_stages')->where('id', $stage->getKey())->exists())->toBeTrue()
        ->and(DB::table('support_escalation_stage_groups')->count())->toBe(0)
        ->and($entry->context['stages'])->toBe(1);
});

it('answers 404 for another operator\'s group', function (): void {
    $group = supportEscalationGroup((string) Str::ulid(), 'Fremd', [$this->a->id]);

    $this->actingAs($this->manager)->putJson($this->url.'/'.$group->id, ['name' => 'Mine', 'userIds' => []])->assertNotFound();
    $this->actingAs($this->manager)->deleteJson($this->url.'/'.$group->id)->assertNotFound();

    expect($group->refresh()->name)->toBe('Fremd');
});

it('allows an empty group', function (): void {
    $this->actingAs($this->manager)->post($this->url, ['name' => 'Leer', 'userIds' => []])->assertRedirect();

    expect(SupportEscalationGroup::query()->where('name', 'Leer')->exists())->toBeTrue();
});

it('refuses more than 200 members', function (): void {
    $ids = array_map(fn (): string => (string) Str::ulid(), range(1, 201));

    $this->actingAs($this->manager)->postJson($this->url, ['name' => 'Gross', 'userIds' => $ids])
        ->assertUnprocessable()->assertJsonValidationErrors('userIds');

    expect(SupportEscalationGroup::query()->count())->toBe(0);
});

it('refuses renaming into another group\'s name in a different case, and allows keeping one\'s own', function (): void {
    supportEscalationGroup($this->operator->getKey(), 'Technik');
    $mine = supportEscalationGroup($this->operator->getKey(), 'Orga');

    $this->actingAs($this->manager)->putJson($this->url.'/'.$mine->id, ['name' => 'TECHNIK', 'userIds' => []])
        ->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->actingAs($this->manager)->putJson($this->url.'/'.$mine->id, ['name' => 'ORGA', 'userIds' => []])->assertRedirect();

    expect($mine->refresh()->name)->toBe('ORGA');
});

it('answers a validation error, not a 500, when a concurrent save takes the name first', function (): void {
    SupportEscalationGroup::creating(function (SupportEscalationGroup $group): void {
        DB::table('support_escalation_groups')->insert([
            'id' => (string) Str::ulid(), 'operator_id' => $group->operator_id, 'name' => strtoupper($group->name),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    });

    $this->actingAs($this->manager)->postJson($this->url, ['name' => 'Technik', 'userIds' => []])
        ->assertUnprocessable()->assertJsonValidationErrors('name');

    expect(SupportEscalationGroup::query()->count())->toBe(0);
});

it('answers 404 for a group deleted meanwhile and audits a second delete once', function (): void {
    $group = supportEscalationGroup($this->operator->getKey(), 'Technik');
    $stale = SupportEscalationGroup::query()->findOrFail($group->id);
    $stale2 = SupportEscalationGroup::query()->findOrFail($group->id);
    $group->delete();

    expect(fn () => app(UpdateEscalationGroup::class)->handle($stale, 'Neu', []))
        ->toThrow(ModelNotFoundException::class);

    app(DeleteEscalationGroup::class)->handle($stale2);

    expect(AuditLogEntry::query()->where('action', 'support.escalation-group.deleted')->count())->toBe(0);
});
