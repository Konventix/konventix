<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Platform\Models\Brand;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Models\SupportRequest;

/*
 * The "Notified" card on the request's detail page (D-ESC-11). Since #649
 * AP4 it is Messaging's `NoticeTimelineCard` fed with the request's notice
 * timeline (`detail.noticeTimelines`); names, skipped people and the pending
 * stage are unchanged.
 */

beforeEach(function (): void {
    $this->operator = supportOperator('admin.escalation-detail.test');
    $this->brand = Brand::factory()->for($this->operator)->create();
    $this->admin = supportConsoleUser($this->operator);
    $this->a = supportEscalationDesk($this->brand->id, 'Desk A');
});

it('shows who was notified at which stage, with names, on the detail page', function (): void {
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $ghost = (string) Str::ulid();
    supportEscalationRow($request, 1, [$this->a->id], skipped: [$ghost]);

    $this->actingAs($this->admin)
        ->get('http://admin.escalation-detail.test/admin/support-requests/'.$request->getKey())
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/support-requests/Show')
            ->where('detail.noticeTimelines.0.type', 'support.request-opened')
            ->where('detail.noticeTimelines.0.typeLabel', 'New support request')
            ->where('detail.noticeTimelines.0.stages.0.position', 1)
            ->where('detail.noticeTimelines.0.stages.0.notified.0', $this->a->name)
            ->where('detail.noticeTimelines.0.stages.0.skipped.0', 'Deleted account')
            // D-NTF-04: Support keeps its own reactions — no "acknowledge".
            ->where('detail.noticeTimelines.0.state.canAcknowledge', false));
});

it('lists people reached through a role by name in the timeline', function (): void {
    $holder = supportRoleMember($this->brand->id, 'Technik');
    supportEscalationStage($this->operator->getKey(), 1, [], roleKeys: ['name:Technik']);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    supportEscalationNotice($request, clock: now());
    supportEscalationAdvance($request);

    $this->actingAs($this->admin)
        ->get('http://admin.escalation-detail.test/admin/support-requests/'.$request->getKey())
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('detail.noticeTimelines.0.stages.0.notified.0', $holder->name));
});

it('carries the pending clock in the detail data (#483)', function (): void {
    // Opening a received request is itself a reaction and stops the clock; a
    // request already past `received` (moved without the Action) keeps it,
    // which is how the card's pending line can be seen here.
    // One instant for both sides: computing it twice let a slow runner cross
    // a second boundary between the write and the assertion.
    $nextStageAt = now()->addMinutes(20)->startOfSecond();
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->inState(SupportRequestState::InProgress)->create();
    supportEscalationRow($request, 1, [$this->a->id]);
    supportEscalationNotice($request, stageReached: 1, clock: $nextStageAt);

    $this->actingAs($this->admin)
        ->get('http://admin.escalation-detail.test/admin/support-requests/'.$request->getKey())
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('detail.noticeTimelines.0.nextStageAt', $nextStageAt->toIso8601String()));
});

it('carries no timeline for a request that never escalated (#483)', function (): void {
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    $this->actingAs($this->admin)
        ->get('http://admin.escalation-detail.test/admin/support-requests/'.$request->getKey())
        ->assertInertia(fn (AssertableInertia $page) => $page->where('detail.noticeTimelines', []));
});

it('carries the filing brand zone for the next-stage time', function (): void {
    supportEscalationTimezone($this->brand->id, 'Pacific/Auckland');
    $branded = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $console = SupportRequest::factory()->create(['filed_on_brand_id' => null]);

    $this->actingAs($this->admin)
        ->get('http://admin.escalation-detail.test/admin/support-requests/'.$branded->getKey())
        ->assertInertia(fn (AssertableInertia $page) => $page->where('detail.escalationTimezone', 'Pacific/Auckland'));

    $this->actingAs($this->admin)
        ->get('http://admin.escalation-detail.test/admin/support-requests/'.$console->getKey())
        ->assertInertia(fn (AssertableInertia $page) => $page->where('detail.escalationTimezone', config('app.timezone')));
});
