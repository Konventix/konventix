<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Support\Actions\AssignSupportRequest;
use Konventix\Support\Actions\MarkKnownIssue;
use Konventix\Support\Actions\MarkSupportRequestSeen;
use Konventix\Support\Actions\PostSupportMessage;
use Konventix\Support\Actions\SetExternalReference;
use Konventix\Support\Actions\TransitionSupportRequest;
use Konventix\Support\Enums\MessageVisibility;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Models\SupportRequestMessage;
use Konventix\Support\Queries\ReporterContactQuery;
use Konventix\Support\Queries\SupportRequestQuery;
use Konventix\Support\Queries\SupportRequestsQuery;
use Konventix\Support\Queries\SupportRequestToTriageQuery;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0015 for the request console (addendum §4): one denial and one allow
 * test per Action, the row rule on `filed_on_brand_id` (which the
 * dispatcher's brand guard cannot see), and the Queries. The console
 * behaviour itself stays pinned by SupportConsoleTest and SupportTriageTest.
 */
beforeEach(function (): void {
    Queue::fake();

    $this->operator = supportOperator('admin.support-authz.test');
    $this->brand = $this->withBrand();
    $this->brand->forceFill(['operator_id' => $this->operator->getKey()])->save();
    $this->other = Brand::factory()->for($this->operator)->create();
    $this->request = SupportRequest::factory()
        ->filedOnBrand($this->brand->id)
        ->inState(SupportRequestState::Seen)
        ->create();
    $this->url = 'http://admin.support-authz.test/admin/support-requests';
});

it('refuses AssignSupportRequest without the capability, audited', function (): void {
    supportAssertDenied(AssignSupportRequest::class, $this->request, null);

    expect($this->request->refresh()->assigned_to_user_id)->toBeNull();
});

it('refuses MarkKnownIssue without the capability, audited', function (): void {
    supportAssertDenied(MarkKnownIssue::class, request: $this->request, isKnownIssue: true, notice: 'x', actorUserId: 'u');

    expect($this->request->refresh()->is_known_issue)->toBeFalse();
});

it('refuses PostSupportMessage without the capability, audited', function (): void {
    supportAssertDenied(PostSupportMessage::class, request: $this->request, visibility: MessageVisibility::Internal, body: 'no', authorUserId: null);

    expect(SupportRequestMessage::query()->count())->toBe(0);
});

it('refuses SetExternalReference without the capability, audited', function (): void {
    supportAssertDenied(SetExternalReference::class, $this->request, 'GL-1');

    expect($this->request->refresh()->external_reference)->toBeNull();
});

it('refuses TransitionSupportRequest without the capability, audited', function (): void {
    supportAssertDenied(TransitionSupportRequest::class, $this->request, SupportRequestState::InProgress, null);

    expect($this->request->refresh()->state)->toBe(SupportRequestState::Seen);
});

it('refuses MarkSupportRequestSeen without the capability, audited', function (): void {
    $received = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    supportAssertDenied(MarkSupportRequestSeen::class, $received, null);

    expect($received->refresh()->state)->toBe(SupportRequestState::Received);
});

it('lets a triager assign a request to a triage holder and audits it', function (): void {
    $holder = supportHolder($this->brand->id, [Permission::TriageRequests->value], 'Brand Desk');
    supportSignIn($this->operator, supportConsoleUser($this->operator));

    app(ActionDispatcher::class)->dispatch(AssignSupportRequest::class, $this->request, $holder->id);

    $entry = AuditLogEntry::query()->where('action', 'support.request.assigned')->sole();

    expect($this->request->refresh()->assigned_to_user_id)->toBe($holder->id)
        ->and($entry->subject_id)->toBe($this->request->id)
        ->and($entry->context['to'])->toBe($holder->id);
});

it('refuses an assignee who cannot triage here with the validation error the controller used to throw', function (): void {
    $reader = supportHolder($this->brand->id, [Permission::ViewRequests->value], 'Readers');
    supportSignIn($this->operator, supportConsoleUser($this->operator));

    expect(fn () => app(ActionDispatcher::class)->dispatch(AssignSupportRequest::class, $this->request, $reader->id))
        ->toThrow(ValidationException::class);

    expect($this->request->refresh()->assigned_to_user_id)->toBeNull()
        ->and(AuditLogEntry::query()->where('action', 'support.request.assigned')->count())->toBe(0);
});

it('lets a triager mark a known issue', function (): void {
    $admin = supportConsoleUser($this->operator);
    supportSignIn($this->operator, $admin);

    app(ActionDispatcher::class)->dispatch(
        MarkKnownIssue::class,
        request: $this->request,
        isKnownIssue: true,
        notice: 'Paying by card is slow right now.',
        actorUserId: (string) $admin->id,
    );

    expect($this->request->refresh()->is_known_issue)->toBeTrue()
        ->and($this->request->known_issue_notice)->toBe('Paying by card is slow right now.');
});

it('lets a triager post an internal note', function (): void {
    $admin = supportConsoleUser($this->operator);
    supportSignIn($this->operator, $admin);

    app(ActionDispatcher::class)->dispatch(
        PostSupportMessage::class,
        request: $this->request,
        visibility: MessageVisibility::Internal,
        body: 'Looking into it.',
        authorUserId: (string) $admin->id,
    );

    expect(SupportRequestMessage::query()->where('support_request_id', $this->request->id)->sole()->body)->toBe('Looking into it.');
});

it('lets a triager set the external reference and audits it from the Action', function (): void {
    supportSignIn($this->operator, supportConsoleUser($this->operator));

    app(ActionDispatcher::class)->dispatch(SetExternalReference::class, $this->request, '  GL-306  ');

    $entry = AuditLogEntry::query()->where('action', 'support.request.external-reference-set')->sole();

    expect($this->request->refresh()->external_reference)->toBe('GL-306')
        ->and($entry->context['from'])->toBeNull()
        ->and($entry->context['to'])->toBe('GL-306');
});

it('lets a triager move a request', function (): void {
    $admin = supportConsoleUser($this->operator);
    supportSignIn($this->operator, $admin);

    app(ActionDispatcher::class)->dispatch(TransitionSupportRequest::class, $this->request, SupportRequestState::InProgress, (string) $admin->id);

    expect($this->request->refresh()->state)->toBe(SupportRequestState::InProgress);
});

it('lets a viewer without triage mark a received request seen through the narrower Action', function (): void {
    $received = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $viewer = supportConsoleUser($this->operator, [Permission::ViewRequests->value], 'Read Only');
    supportSignIn($this->operator, $viewer);

    app(ActionDispatcher::class)->dispatch(MarkSupportRequestSeen::class, $received, (string) $viewer->id);

    expect($received->refresh()->state)->toBe(SupportRequestState::Seen)
        ->and($received->seen_at)->not->toBeNull();

    // And the same viewer still cannot triage.
    expect(app(ActionDispatcher::class)->can(TransitionSupportRequest::class, $received))->toBeFalse();
});

it('does nothing when MarkSupportRequestSeen meets a request that is no longer received', function (): void {
    $viewer = supportConsoleUser($this->operator, [Permission::ViewRequests->value], 'Read Only');
    supportSignIn($this->operator, $viewer);

    app(ActionDispatcher::class)->dispatch(MarkSupportRequestSeen::class, $this->request, (string) $viewer->id);

    expect($this->request->refresh()->state)->toBe(SupportRequestState::Seen)
        ->and(AuditLogEntry::query()->where('action', 'support.request.state-changed')->count())->toBe(0);
});

it('keeps a brand user to their brand and their own console reports, for Actions as for the inbox', function (): void {
    $desk = brandConsoleUser($this->brand, ['platform.access-admin', Permission::ViewRequests->value, Permission::TriageRequests->value]);
    $foreign = SupportRequest::factory()->filedOnBrand($this->other->id)->create();
    $ownConsole = SupportRequest::factory()->byUser($desk->id)->create();
    $strangersConsole = SupportRequest::factory()->byUser(User::factory()->create()->id)->create();
    supportSignIn($this->operator, $desk, $this->brand->id);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->can(TransitionSupportRequest::class, $this->request))->toBeTrue()
        ->and($dispatcher->can(TransitionSupportRequest::class, $ownConsole))->toBeTrue()
        ->and($dispatcher->can(TransitionSupportRequest::class, $foreign))->toBeFalse()
        ->and($dispatcher->can(TransitionSupportRequest::class, $strangersConsole))->toBeFalse();

    Log::spy();

    expect(fn () => $dispatcher->dispatch(TransitionSupportRequest::class, $foreign, SupportRequestState::InProgress, null))
        ->toThrow(AuthorizationDenied::class);

    assertAuthorizationDeniedLogged(TransitionSupportRequest::class);

    expect($foreign->refresh()->state)->toBe(SupportRequestState::Received);
});

it('lets an operator user act on every request, the brandless ones included', function (): void {
    $console = SupportRequest::factory()->create();
    $foreign = SupportRequest::factory()->filedOnBrand($this->other->id)->create();
    supportSignIn($this->operator, supportConsoleUser($this->operator));
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->can(TransitionSupportRequest::class, $console))->toBeTrue()
        ->and($dispatcher->can(TransitionSupportRequest::class, $foreign))->toBeTrue();
});

it('refuses an Action to a person whose console scope is not resolved', function (): void {
    $admin = supportConsoleUser($this->operator);
    // The capability holds: the permission team is set exactly as
    // supportSignIn() sets it. Only the console scope stays unresolved, so
    // the refusal below comes from the row rule and from nothing else.
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId((string) $this->operator->getKey());
    $registrar->forgetCachedPermissions();
    $this->actingAs($admin->fresh());
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->can(TransitionSupportRequest::class, $this->request))->toBeFalse();

    // The same person, scope resolved, may: the capability was never the problem.
    app(ConsoleScope::class)->resolve($this->operator, $admin);

    expect($dispatcher->can(TransitionSupportRequest::class, $this->request))->toBeTrue();
});

it('narrows SupportRequestsQuery to the console scope and applies the inbox filters', function (): void {
    $desk = brandConsoleUser($this->brand, ['platform.access-admin', Permission::ViewRequests->value]);
    $foreign = SupportRequest::factory()->filedOnBrand($this->other->id)->create();
    $ownConsole = SupportRequest::factory()->byUser($desk->id)->create();
    $strangersConsole = SupportRequest::factory()->create();
    $resolved = SupportRequest::factory()->filedOnBrand($this->brand->id)->inState(SupportRequestState::Resolved)->create();
    supportSignIn($this->operator, $desk, $this->brand->id);
    $dispatcher = app(ActionDispatcher::class);

    $ids = fn (array $filters = [], ?string $search = null): array => $dispatcher
        ->query(SupportRequestsQuery::class, $filters, $search)
        ->pluck('id')->sort()->values()->all();

    expect($ids())->toBe(collect([$this->request->id, $ownConsole->id, $resolved->id])->sort()->values()->all())
        ->and($ids(['state' => SupportRequestsQuery::OPEN]))->toBe(collect([$this->request->id, $ownConsole->id])->sort()->values()->all())
        ->and($ids(['state' => 'resolved']))->toBe([$resolved->id])
        ->and($ids(['assignee' => 'none']))->toContain($this->request->id)
        ->and($ids(['assignee' => 'me']))->toBe([])
        ->and($ids(search: substr($this->request->id, -8)))->toBe([$this->request->id])
        ->and($ids())->not->toContain($foreign->id, $strangersConsole->id);
});

it('lets an operator user read every request through SupportRequestsQuery and offers the console filter', function (): void {
    $console = SupportRequest::factory()->create();
    SupportRequest::factory()->filedOnBrand($this->other->id)->create();
    supportSignIn($this->operator, supportConsoleUser($this->operator));
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(SupportRequestsQuery::class)->count())->toBe(3)
        ->and($dispatcher->query(SupportRequestsQuery::class, ['brand' => SupportRequestsQuery::CONSOLE])->pluck('id')->all())->toBe([$console->id]);
});

it('answers a request outside the scope as not found through SupportRequestQuery and SupportRequestToTriageQuery', function (): void {
    $desk = brandConsoleUser($this->brand, ['platform.access-admin', Permission::ViewRequests->value, Permission::TriageRequests->value]);
    $foreign = SupportRequest::factory()->filedOnBrand($this->other->id)->create();
    supportSignIn($this->operator, $desk, $this->brand->id);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(SupportRequestQuery::class, $this->request->id)->firstOrFail()->id)->toBe($this->request->id)
        ->and(fn () => $dispatcher->query(SupportRequestQuery::class, $foreign->id)->firstOrFail())->toThrow(ModelNotFoundException::class)
        ->and(fn () => $dispatcher->query(SupportRequestToTriageQuery::class, $foreign->id)->firstOrFail())->toThrow(ModelNotFoundException::class);
});

it('loads the whole thread with SupportRequestQuery', function (): void {
    // The escalation rows are no longer the request's to load: since #649
    // AP4 the timeline is Messaging's (SupportEscalationDetailTest).
    SupportRequestMessage::factory()->create(['support_request_id' => $this->request->id, 'visibility' => MessageVisibility::Internal]);
    SupportRequestMessage::factory()->create(['support_request_id' => $this->request->id, 'visibility' => MessageVisibility::External]);
    supportSignIn($this->operator, supportConsoleUser($this->operator));

    $loaded = app(ActionDispatcher::class)->query(SupportRequestQuery::class, $this->request->id)->firstOrFail();

    expect($loaded->messages)->toHaveCount(2)
        ->and($loaded->relationLoaded('messages'))->toBeTrue();
});

it('refuses the console Queries to a person without the capability and logs the denial', function (): void {
    $noView = supportConsoleUser($this->operator, [Permission::TriageRequests->value], 'No View');
    supportSignIn($this->operator, $noView);
    $dispatcher = app(ActionDispatcher::class);
    Log::spy();

    expect(fn () => $dispatcher->query(SupportRequestsQuery::class))->toThrow(AuthorizationDenied::class)
        ->and($dispatcher->canQuery(SupportRequestsQuery::class))->toBeFalse()
        ->and($dispatcher->canQuery(SupportRequestQuery::class))->toBeFalse()
        ->and($dispatcher->canQuery(SupportRequestToTriageQuery::class))->toBeTrue()
        ->and($dispatcher->canQuery(ReporterContactQuery::class))->toBeFalse();

    assertAuthorizationDeniedLogged(SupportRequestsQuery::class);
});

it('marks a received request seen when a viewer without triage opens it, as before', function (): void {
    $received = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $viewer = supportConsoleUser($this->operator, [Permission::ViewRequests->value], 'Read Only');

    $this->actingAs($viewer)->get($this->url.'/'.$received->id)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('canTriage', false));

    expect($received->refresh()->state)->toBe(SupportRequestState::Seen);
});

it('answers 403 to a person with neither capability and 404 to a foreign request, on the write routes', function (): void {
    $foreign = SupportRequest::factory()->filedOnBrand($this->other->id)->create();
    $desk = brandConsoleUser($this->brand, ['platform.access-admin', Permission::ViewRequests->value, Permission::TriageRequests->value]);
    $readOnly = supportConsoleUser($this->operator, [Permission::ViewRequests->value], 'Read Only');

    $this->actingAs($readOnly)
        ->patch($this->url.'/'.$foreign->id.'/state', ['state' => 'in_progress'])
        ->assertForbidden();

    $this->actingAs($desk)
        ->patch($this->url.'/'.$foreign->id.'/state', ['state' => 'in_progress'])
        ->assertNotFound();
});
