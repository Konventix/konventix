<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Messaging\Actions\SaveNoticeChain;
use Konventix\Messaging\Actions\UpdateNoticeGroup;
use Konventix\Messaging\Events\NoticeStageReached;
use Konventix\Messaging\Models\ChainStage;
use Konventix\Messaging\Notices\NoticeDelivery;
use Konventix\Messaging\Notices\NoticeRequest;
use Konventix\Messaging\Notices\RaiseNotice;
use Konventix\Messaging\Notices\StopNoticeClocks;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Support\Actions\PurgeSupportRequests;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Events\SupportRequestOpened;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Notices\RequestNotices;
use Konventix\Support\Notices\RequestNoticeSubject;

/**
 * ADR-0015 for the escalation and the Support system paths (addendum §4).
 * Since #649 AP4 the escalation's settings are Messaging's chains page
 * (`messaging.manage-notice-chains`) and its Actions Messaging's, pinned by
 * Messaging's own suite; what stays here is Support's side of it: the
 * system-only paths, Support's type through the chain Actions, the named
 * system actors, and the console entry.
 */
beforeEach(function (): void {
    Queue::fake();

    $this->operator = supportOperator('admin.support-esc-authz.test');
    app(OperatorContext::class)->set($this->operator);
    $this->operatorId = (string) $this->operator->getKey();
    $this->brand = Brand::factory()->for($this->operator)->create(['name' => 'Sxlan']);
    $this->manager = supportConsoleUser($this->operator, [Permission::ViewRequests->value, 'messaging.manage-notice-chains'], 'Escalation Manager');
    $this->plain = supportConsoleUser($this->operator, [Permission::ViewRequests->value, Permission::TriageRequests->value], 'Plain Desk');
    $this->desk = supportEscalationDesk($this->brand->id, 'Desk A');
});

function supportAuthzNoticeRequest(SupportRequest $request): NoticeRequest
{
    return new NoticeRequest(
        typeKey: RequestNoticeSubject::TYPE,
        brandId: $request->filed_on_brand_id,
        subjectType: RequestNoticeSubject::SUBJECT_TYPE,
        subjectId: (string) $request->getKey(),
        dedupeKey: RequestNoticeSubject::dedupeKey((string) $request->getKey()),
        payload: app(RequestNotices::class)->raised($request),
    );
}

it('refuses the system-only paths to a person without the capability, audited', function (): void {
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    supportAssertDenied(RaiseNotice::class, supportAuthzNoticeRequest($request));
    supportAssertDenied(StopNoticeClocks::class, RequestNoticeSubject::SUBJECT_TYPE, (string) $request->getKey());
    supportAssertDenied(PurgeSupportRequests::class, null);

    expect(supportNotice($request))->toBeNull();
});

it('refuses the system-only paths to a person who manages the chains', function (): void {
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    supportSignIn($this->operator, $this->manager);
    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->dispatch(RaiseNotice::class, supportAuthzNoticeRequest($request)))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(PurgeSupportRequests::class, null))->toThrow(AuthorizationDenied::class);

    expect(supportNotice($request))->toBeNull();
});

it('lets a chains manager save Support\'s chain and audits it', function (): void {
    supportSignIn($this->operator, $this->manager);

    app(ActionDispatcher::class)->dispatch(SaveNoticeChain::class, $this->operatorId, RequestNoticeSubject::TYPE, NoticeDelivery::Chain, [
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => [$this->desk->id], 'groupIds' => [], 'roleKeys' => [], 'brandIds' => null, 'includesOnCall' => false],
    ]);

    expect(ChainStage::query()->where('operator_id', $this->operatorId)->where('notice_type', RequestNoticeSubject::TYPE)->count())->toBe(1)
        ->and(AuditLogEntry::query()->where('action', 'messaging.notice-chain.saved')->count())->toBe(1);
});

it('keeps a chains manager to their own operator', function (): void {
    $foreign = supportOperator('admin.foreign-esc.test');
    $foreignId = (string) $foreign->getKey();
    $group = supportEscalationGroup($foreignId, 'Foreign');
    supportSignIn($this->operator, $this->manager);
    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->dispatch(UpdateNoticeGroup::class, $group, 'X', []))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(SaveNoticeChain::class, $foreignId, RequestNoticeSubject::TYPE, NoticeDelivery::Chain, []))->toThrow(AuthorizationDenied::class);

    expect($group->refresh()->name)->toBe('Foreign');
});

it('shows no escalation entry of Support\'s own, and the chains entry only to a chains manager', function (): void {
    $labels = fn ($user): array => collect($this->actingAs($user)
        ->get('http://admin.support-esc-authz.test/admin')
        ->assertOk()
        ->viewData('page')['props']['admin']['navigation'])->pluck('label')->all();

    expect($labels($this->manager))->toContain('Notification chains')->not->toContain('Escalation')
        ->and($labels($this->plain))->not->toContain('Notification chains')->not->toContain('Escalation');
});

it('runs the opening listener as support:escalate-on-open and the tick as messaging:advance-notices', function (): void {
    $second = supportEscalationDesk($this->brand->id, 'Desk B');
    supportEscalationStage($this->operatorId, 1, [$this->desk->id]);
    supportEscalationStage($this->operatorId, 2, [$second->id], delay: 30, pause: false);
    $this->travelTo(CarbonImmutable::parse('2026-10-14 10:00:00', 'UTC'));
    $actors = [];
    Event::listen(NoticeStageReached::class, function () use (&$actors): void {
        $actors[] = app(ActorContext::class)->current()?->id;
    });
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    event(new SupportRequestOpened((string) $request->getKey(), $this->brand->id, null, ['function'], null));
    $this->travelTo(now()->addMinutes(31));
    $this->artisan('messaging:advance-notices')->assertSuccessful();

    expect($actors)->toBe(['support:escalate-on-open', 'messaging:advance-notices']);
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
