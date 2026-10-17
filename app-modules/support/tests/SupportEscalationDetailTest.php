<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Platform\Models\Brand;
use Konventix\Support\Actions\EscalateSupportRequest;
use Konventix\Support\Data\SupportRequestDetailData;
use Konventix\Support\Models\SupportRequest;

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
            ->where('detail.escalations.0.stagePosition', 1)
            ->where('detail.escalations.0.notified.0.name', $this->a->name)
            ->where('detail.escalations.0.skipped.0.id', $ghost)
            ->where('detail.escalations.0.skipped.0.name', null));
});

it('lists people reached through a role by name in the timeline', function (): void {
    $holder = supportRoleMember($this->brand->id, 'Technik');
    supportEscalationStage($this->operator->getKey(), 1, [], roleKeys: ['name:Technik']);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    app(EscalateSupportRequest::class)->handle($request, 1);

    $this->actingAs($this->admin)
        ->get('http://admin.escalation-detail.test/admin/support-requests/'.$request->getKey())
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('detail.escalations.0.notified.0.name', $holder->name));
});

it('carries the pending clock in the detail data', function (): void {
    // Opening the page is itself a reaction and clears the clock, so the
    // pending line is pinned on the Data shape, not through show().
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create(['next_escalation_at' => now()->addMinutes(20)]);

    $detail = SupportRequestDetailData::ofRequest(
        request: $request, brandLabel: 'x', reporterContact: null, messages: [],
        pageLogsUrl: null, submitLogsUrl: null, escalations: [], nextEscalationAt: $request->next_escalation_at,
    );

    expect($detail->nextEscalationAt)->toBe($request->next_escalation_at->toIso8601String());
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
