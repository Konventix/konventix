<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Support\Actions\CreateEscalationGroup;
use Konventix\Support\Actions\DeleteEscalationGroup;
use Konventix\Support\Actions\EscalateSupportRequest;
use Konventix\Support\Actions\PurgeSupportRequests;
use Konventix\Support\Actions\SaveEscalationStages;
use Konventix\Support\Actions\StartEscalation;
use Konventix\Support\Actions\UpdateEscalationGroup;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Events\SupportRequestEscalated;
use Konventix\Support\Events\SupportRequestOpened;
use Konventix\Support\Models\SupportEscalationGroup;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Models\SupportRequestEscalation;
use Konventix\Support\Queries\EscalationGroupsQuery;
use Konventix\Support\Queries\EscalationSettingsQuery;

/**
 * ADR-0015 for the escalation settings and the Support system paths
 * (addendum §4): one denial and one allow test per Action, the operator row
 * rule, the two settings Queries, the system-only rule and the named system
 * actors. The routes themselves stay pinned by EscalationSettingsAdminTest
 * and EscalationGroupsAdminTest.
 */
beforeEach(function (): void {
    Queue::fake();

    $this->operator = supportOperator('admin.support-esc-authz.test');
    app(OperatorContext::class)->set($this->operator);
    $this->operatorId = (string) $this->operator->getKey();
    $this->brand = Brand::factory()->for($this->operator)->create(['name' => 'Sxlan']);
    $this->manager = supportConsoleUser($this->operator, [Permission::ViewRequests->value, Permission::ManageEscalation->value], 'Escalation Manager');
    $this->plain = supportConsoleUser($this->operator, [Permission::ViewRequests->value, Permission::TriageRequests->value], 'Plain Desk');
    $this->desk = supportEscalationDesk($this->brand->id, 'Desk A');
});

it('refuses CreateEscalationGroup without the capability, audited', function (): void {
    supportAssertDenied(CreateEscalationGroup::class, $this->operatorId, 'Technik', []);

    expect(SupportEscalationGroup::query()->count())->toBe(0);
});

it('refuses UpdateEscalationGroup without the capability, audited', function (): void {
    $group = supportEscalationGroup($this->operatorId, 'Technik');

    supportAssertDenied(UpdateEscalationGroup::class, $group, 'Neu', []);

    expect($group->refresh()->name)->toBe('Technik');
});

it('refuses DeleteEscalationGroup without the capability, audited', function (): void {
    $group = supportEscalationGroup($this->operatorId, 'Technik');

    supportAssertDenied(DeleteEscalationGroup::class, $group);

    expect(SupportEscalationGroup::query()->whereKey($group->id)->exists())->toBeTrue();
});

it('refuses SaveEscalationStages without the capability, audited', function (): void {
    supportAssertDenied(SaveEscalationStages::class, $this->operatorId, []);

    expect(DB::table('support_escalation_stages')->count())->toBe(0);
});

it('refuses the system-only Actions to a person without the capability, audited', function (): void {
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    supportAssertDenied(EscalateSupportRequest::class, $request, 1);
    supportAssertDenied(StartEscalation::class, $request);
    supportAssertDenied(PurgeSupportRequests::class, null);

    expect(SupportRequestEscalation::query()->count())->toBe(0);
});

it('refuses the system-only Actions to a person who holds manage-escalation', function (): void {
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    supportSignIn($this->operator, $this->manager);
    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->dispatch(EscalateSupportRequest::class, $request, 1))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(StartEscalation::class, $request))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(PurgeSupportRequests::class, null))->toThrow(AuthorizationDenied::class);

    expect(SupportRequestEscalation::query()->count())->toBe(0);
});

it('lets a manager create, update and delete a group and audits each', function (): void {
    supportSignIn($this->operator, $this->manager);
    $dispatcher = app(ActionDispatcher::class);

    $group = $dispatcher->dispatch(CreateEscalationGroup::class, $this->operatorId, 'Technik', [$this->desk->id]);
    $dispatcher->dispatch(UpdateEscalationGroup::class, $group, 'Technik 2', []);

    expect($group->refresh()->name)->toBe('Technik 2');

    $dispatcher->dispatch(DeleteEscalationGroup::class, $group);

    expect(SupportEscalationGroup::query()->count())->toBe(0)
        ->and(AuditLogEntry::query()->where('action', 'support.escalation-group.created')->count())->toBe(1)
        ->and(AuditLogEntry::query()->where('action', 'support.escalation-group.updated')->count())->toBe(1)
        ->and(AuditLogEntry::query()->where('action', 'support.escalation-group.deleted')->count())->toBe(1);
});

it('lets a manager save the stage list', function (): void {
    supportSignIn($this->operator, $this->manager);

    app(ActionDispatcher::class)->dispatch(SaveEscalationStages::class, $this->operatorId, [
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => [$this->desk->id], 'groupIds' => [], 'roleKeys' => []],
    ]);

    expect(DB::table('support_escalation_stages')->where('operator_id', $this->operatorId)->count())->toBe(1)
        ->and(AuditLogEntry::query()->where('action', 'support.escalation.saved')->count())->toBe(1);
});

it('keeps a manager to their own operator: groups and stage lists of another operator are refused', function (): void {
    $foreign = supportOperator('admin.foreign-esc.test');
    $foreignId = (string) $foreign->getKey();
    $group = supportEscalationGroup($foreignId, 'Foreign');
    supportSignIn($this->operator, $this->manager);
    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->dispatch(UpdateEscalationGroup::class, $group, 'X', []))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(DeleteEscalationGroup::class, $group))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(CreateEscalationGroup::class, $foreignId, 'X', []))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(SaveEscalationStages::class, $foreignId, []))->toThrow(AuthorizationDenied::class);

    expect($group->refresh()->name)->toBe('Foreign')
        ->and(SupportEscalationGroup::query()->count())->toBe(1);
});

it('narrows the settings Queries to the operator and orders them', function (): void {
    $foreign = supportOperator('admin.foreign-esc-query.test');
    supportEscalationGroup($this->operatorId, 'Zulu');
    supportEscalationGroup($this->operatorId, 'alpha');
    supportEscalationGroup((string) $foreign->getKey(), 'Foreign');
    supportEscalationStage($this->operatorId, 2, [$this->desk->id], delay: 30);
    supportEscalationStage($this->operatorId, 1, [$this->desk->id]);
    supportEscalationStage((string) $foreign->getKey(), 1, [$this->desk->id]);
    supportSignIn($this->operator, $this->manager);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(EscalationGroupsQuery::class, $this->operatorId)->pluck('name')->all())->toBe(['alpha', 'Zulu'])
        ->and($dispatcher->query(EscalationSettingsQuery::class, $this->operatorId)->pluck('position')->all())->toBe([1, 2])
        // Asking for another operator's rows reads nothing.
        ->and($dispatcher->query(EscalationGroupsQuery::class, (string) $foreign->getKey())->count())->toBe(0)
        ->and($dispatcher->query(EscalationSettingsQuery::class, (string) $foreign->getKey())->count())->toBe(0);
});

it('refuses the settings Queries to a person without manage-escalation', function (): void {
    supportSignIn($this->operator, $this->plain);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->canQuery(EscalationSettingsQuery::class))->toBeFalse()
        ->and($dispatcher->canQuery(EscalationGroupsQuery::class))->toBeFalse()
        ->and(fn () => $dispatcher->query(EscalationGroupsQuery::class, $this->operatorId))->toThrow(AuthorizationDenied::class);
});

it('shows the Escalation entry only to a person who may run the settings query', function (): void {
    $labels = fn ($user): array => collect($this->actingAs($user)
        ->get('http://admin.support-esc-authz.test/admin')
        ->assertOk()
        ->viewData('page')['props']['admin']['navigation'])->pluck('label')->all();

    expect($labels($this->manager))->toContain('Escalation')
        ->and($labels($this->plain))->not->toContain('Escalation');
});

it('runs the opening listener as support:escalate-on-open and the tick as support:escalate', function (): void {
    $second = supportEscalationDesk($this->brand->id, 'Desk B');
    supportEscalationStage($this->operatorId, 1, [$this->desk->id]);
    supportEscalationStage($this->operatorId, 2, [$second->id], delay: 30, pause: false);
    $this->travelTo(CarbonImmutable::parse('2026-10-14 10:00:00', 'UTC'));
    $actors = [];
    Event::listen(SupportRequestEscalated::class, function () use (&$actors): void {
        $actors[] = app(ActorContext::class)->current()?->id;
    });
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    event(new SupportRequestOpened((string) $request->getKey(), $this->brand->id, null, ['function'], null));
    $this->travelTo(now()->addMinutes(31));
    $this->artisan('support:escalate')->assertSuccessful();

    expect($actors)->toBe(['support:escalate-on-open', 'support:escalate']);
});

it('runs the retention sweep as support:purge-requests', function (): void {
    SupportRequest::factory()->closedAt(now()->subDays(400))->create();
    $actor = null;
    DB::listen(function ($query) use (&$actor): void {
        if (str_contains($query->sql, 'delete from "support_requests"')) {
            $actor = app(ActorContext::class)->current()?->id;
        }
    });

    $this->artisan('support:purge-requests')->assertSuccessful();

    expect($actor)->toBe('support:purge-requests')
        ->and(SupportRequest::query()->count())->toBe(0);
});
