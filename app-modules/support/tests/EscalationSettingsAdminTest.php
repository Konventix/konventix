<?php

declare(strict_types=1);

use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Notices\RequestNoticeSubject;

/*
 * The escalation's settings (#464, #495) are Messaging's chains page since
 * #649 AP4 (ADR-0095): Support's old page redirects there with Support's
 * notice type picked, and the page asks Support's `RequestNoticeSubject`
 * who can see a request on each brand and on the console (D-ESC-09). The
 * page's own rules — saving, ordering, limits, groups — are pinned by
 * Messaging's `NoticeChainsAdminTest`; what is Support's is pinned here,
 * including the cases #483 found untested: the brand-only member, the
 * console, and the throttle on the member search.
 */

beforeEach(function (): void {
    $this->operator = supportOperator('admin.escalation-settings.test');
    app(OperatorContext::class)->set($this->operator);
    $this->brand = Brand::factory()->for($this->operator)->create(['name' => 'Sxlan']);
    $this->other = Brand::factory()->for($this->operator)->create(['name' => 'Zeltlager']);
    $this->host = 'http://admin.escalation-settings.test';
    $this->chains = $this->host.'/admin/notifications/chains';
    $this->manager = supportConsoleUser($this->operator, [
        Permission::ViewRequests->value, 'messaging.manage-notice-chains',
    ], 'Escalation Manager');
    $this->a = supportEscalationDesk($this->brand->id, 'Desk A');
});

it('redirects the old escalation page to the chains page with Support\'s type picked', function (): void {
    $this->actingAs($this->manager)
        ->get($this->host.'/admin/support/escalation')
        ->assertRedirect('/admin/notifications/chains?type='.RequestNoticeSubject::TYPE);
});

it('shows Support\'s default chain (D-ESC-08) in words while nothing is configured', function (): void {
    $this->actingAs($this->manager)->get($this->chains.'?type='.RequestNoticeSubject::TYPE)->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/notifications/chains/Index')
        ->where('type', RequestNoticeSubject::TYPE)
        ->where('delivery', 'chain')
        ->where('stages', [])
        ->where('types', fn ($types): bool => collect($types)->firstWhere('key', RequestNoticeSubject::TYPE)['label'] === 'New support request')
        ->where('defaultStages.0.delayMinutes', 0)
        ->where('defaultStages.0.pauseAtNight', false)
        ->where('defaultStages.0.brandOnly', false)
        ->where('defaultStages.1.delayMinutes', 240)
        ->where('defaultStages.1.pauseAtNight', true)
        ->where('defaultStages.1.brandOnly', true)
        ->where('defaultStages.1.targets', ['Holders of support.triage-requests on the brand']));
});

it('warns about a brand-only member on the other brands and the console (#483)', function (): void {
    // Desk A sees requests of Sxlan only: not Zeltlager's, not the console's.
    supportEscalationStage($this->operator->getKey(), 1, [$this->a->id]);

    $this->actingAs($this->manager)->get($this->chains.'?type='.RequestNoticeSubject::TYPE)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('stages.0.members.0.name', $this->a->name)
        ->where('stages.0.members.0.lacksAccess', fn ($lacks): bool => collect($lacks)->contains('Zeltlager')
            && collect($lacks)->contains('Console')
            && ! collect($lacks)->contains('Sxlan')));
});

it('warns about a console user who cannot open a brand\'s requests, and not about the console (#483)', function (): void {
    $consoleOnly = supportConsoleUser($this->operator, [], 'Console only');
    supportEscalationStage($this->operator->getKey(), 1, [$consoleOnly->id]);

    $this->actingAs($this->manager)->get($this->chains.'?type='.RequestNoticeSubject::TYPE)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('stages.0.members.0.lacksAccess', fn ($lacks): bool => collect($lacks)->contains('Sxlan')
            && collect($lacks)->contains('Zeltlager')
            && ! collect($lacks)->contains('Console')));
});

it('tells the member picker which places a hit cannot open', function (): void {
    $noView = supportHolder($this->brand->id, [Permission::TriageRequests->value], 'Triage only');

    $hit = collect($this->actingAs($this->manager)
        ->getJson($this->chains.'/members?type='.RequestNoticeSubject::TYPE.'&q='.substr($noView->email, 0, 8))
        ->assertOk()
        ->json('users'))->firstWhere('id', $noView->id);

    expect($hit['lacksAccess'])->toContain('Sxlan')->toContain('Console');

    $desk = collect($this->actingAs($this->manager)
        ->getJson($this->chains.'/members?type='.RequestNoticeSubject::TYPE.'&q='.substr($this->a->email, 0, 8))
        ->json('users'))->firstWhere('id', $this->a->id);

    expect($desk['lacksAccess'])->not->toContain('Sxlan');
});

it('throttles the member search (#483)', function (): void {
    RateLimiter::clear('platform-user-search:'.$this->manager->getKey());

    for ($i = 0; $i < 60; $i++) {
        $this->actingAs($this->manager)->getJson($this->chains.'/members?q=de')->assertOk();
    }

    $this->actingAs($this->manager)->getJson($this->chains.'/members?q=de')->assertStatus(429);
});
