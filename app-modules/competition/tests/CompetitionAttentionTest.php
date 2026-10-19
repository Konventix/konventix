<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleSelection;
use Laravel\Pennant\Feature;

/**
 * Competition's lines in the dashboard's "needs attention" list (ADR-0015
 * step 4, addendum §7): per running tournament its open disputes (always a
 * warning), per leaderboard stage its unconfirmed scores (a warning after
 * thirty minutes), each linking to the desk. Read through `OpenDisputesQuery`
 * and `UnverifiedScoresQuery`, so a console user without
 * `competition.record-results` is offered nothing. The clock stands at
 * 2026-11-21 20:00 UTC. Helpers prefixed `compAttn`.
 */
function compAttnDispute(Competition $competition, string $at, ?string $resolvedAt = null, ?Stage $stage = null): void
{
    CompetitionMatch::factory()->create([
        'competition_id' => $competition->id,
        'stage_id' => $stage?->id,
        'disputed_at' => $at,
        'dispute_resolved_at' => $resolvedAt,
    ]);
}

function compAttnScore(Stage $stage, string $updatedAt, bool $verified = false): void
{
    $entrant = Entrant::factory()->create(['competition_id' => $stage->competition_id]);
    $entry = (new ScoreEntry)->forceFill([
        'stage_id' => $stage->id,
        'entrant_id' => $entrant->id,
        'value' => 10,
        'verified_at' => $verified ? $updatedAt : null,
    ]);
    $entry->save();
    ScoreEntry::withoutBrandScope()->whereKey($entry->id)->update(['updated_at' => $updatedAt]);
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-21 20:00:00', 'UTC'));
    $this->a = Brand::factory()->create(['slug' => 'attn-comp-a', 'name' => 'Brand A']);
    $this->b = Brand::factory()->create(['slug' => 'attn-comp-b', 'name' => 'Brand B']);
    $this->activateModule('competition', $this->a);
    $this->activateModule('competition', $this->b);

    $this->withBrand($this->a);
    $this->cup = Competition::factory()->create(['name' => 'Main Cup', 'status' => CompetitionStatus::Running]);
    $this->over = Competition::factory()->create(['name' => 'Old Cup', 'status' => CompetitionStatus::Finished]);
    $this->board = Stage::factory()->leaderboard()->create(['competition_id' => $this->cup->id, 'name' => 'Time trial']);

    $this->withBrand($this->b);
    $this->side = Competition::factory()->create(['name' => 'Side Cup', 'status' => CompetitionStatus::SignupClosed]);
});

it('lists the open disputes per tournament as a warning and the unconfirmed scores per stage, with the desk as link', function (): void {
    [, $reader] = dashboardConsoleOperator(['competition.record-results'], 'admin.attn-comp.test');
    $this->withBrand($this->a);
    compAttnDispute($this->cup, '2026-11-21 19:40:00');
    compAttnDispute($this->cup, '2026-11-21 19:55:00');
    compAttnDispute($this->cup, '2026-11-21 18:00:00', '2026-11-21 18:30:00');
    compAttnDispute($this->over, '2026-11-21 17:00:00');
    compAttnScore($this->board, '2026-11-21 19:50:00');
    compAttnScore($this->board, '2026-11-21 19:20:00', verified: true);
    $this->withBrand($this->b);
    compAttnDispute($this->side, '2026-11-21 19:58:00');

    $items = collect(dashboardAttentionFor($reader, 'admin.attn-comp.test'))->keyBy('key');

    expect($items->keys()->all())->toEqualCanonicalizing([
        "competition.disputes.{$this->cup->id}",
        "competition.disputes.{$this->side->id}",
        "competition.scores.{$this->board->id}",
    ])
        ->and($items["competition.disputes.{$this->cup->id}"])->toBe([
            'key' => "competition.disputes.{$this->cup->id}",
            'label' => 'Open disputes: Main Cup',
            'count' => 2,
            'oldestAt' => '2026-11-21T19:40:00+00:00',
            'url' => "/admin/competitions/{$this->cup->id}/desk",
            'severity' => 'warning',
        ])
        ->and($items["competition.scores.{$this->board->id}"])->toBe([
            'key' => "competition.scores.{$this->board->id}",
            'label' => 'Unconfirmed scores: Main Cup, Time trial',
            'count' => 1,
            'oldestAt' => '2026-11-21T19:50:00+00:00',
            'url' => "/admin/competitions/{$this->cup->id}/desk?stage={$this->board->id}",
            'severity' => 'info',
        ]);
});

it('links the open dispute to the stage of its oldest dispute', function (): void {
    [, $reader] = dashboardConsoleOperator(['competition.record-results'], 'admin.attn-comp.test');
    $this->withBrand($this->a);
    $second = Stage::factory()->create(['competition_id' => $this->cup->id, 'name' => 'Finals', 'sequence' => 2]);
    compAttnDispute($this->cup, '2026-11-21 19:50:00', stage: $second);
    compAttnDispute($this->cup, '2026-11-21 19:40:00', stage: $second);

    $items = collect(dashboardAttentionFor($reader, 'admin.attn-comp.test'))->keyBy('key');

    expect($items["competition.disputes.{$this->cup->id}"]['url'])
        ->toBe("/admin/competitions/{$this->cup->id}/desk?stage={$second->id}");
});

it('turns unconfirmed scores into a warning after thirty minutes', function (): void {
    [, $reader] = dashboardConsoleOperator(['competition.record-results'], 'admin.attn-comp.test');
    $this->withBrand($this->a);
    compAttnScore($this->board, '2026-11-21 19:29:59');

    $items = collect(dashboardAttentionFor($reader, 'admin.attn-comp.test'))->keyBy('key');

    expect($items["competition.scores.{$this->board->id}"]['severity'])->toBe('warning');
});

it('keeps unconfirmed scores at info up to exactly thirty minutes', function (): void {
    [, $reader] = dashboardConsoleOperator(['competition.record-results'], 'admin.attn-comp.test');
    $this->withBrand($this->a);
    compAttnScore($this->board, '2026-11-21 19:30:00');

    $items = collect(dashboardAttentionFor($reader, 'admin.attn-comp.test'))->keyBy('key');

    expect($items["competition.scores.{$this->board->id}"]['severity'])->toBe('info');
});

it('reads one brand when a brand is picked, and keeps a brand user to their brand', function (): void {
    [, $reader] = dashboardConsoleOperator(['competition.record-results'], 'admin.attn-comp.test');
    $this->withBrand($this->a);
    compAttnDispute($this->cup, '2026-11-21 19:40:00');
    $this->withBrand($this->b);
    compAttnDispute($this->side, '2026-11-21 19:58:00');

    $picked = dashboardAttentionFor($reader, 'admin.attn-comp.test', [ConsoleSelection::SESSION_BRAND => $this->b->getKey()]);
    expect(collect($picked)->pluck('key')->all())->toBe(["competition.disputes.{$this->side->id}"]);

    $user = brandConsoleUser($this->a, ['platform.access-admin', 'competition.record-results']);
    expect(collect(dashboardAttentionFor($user, 'admin.attn-comp.test'))->pluck('key')->all())->toBe(["competition.disputes.{$this->cup->id}"]);
});

it('says nothing for a brand with Competition off', function (): void {
    [, $reader] = dashboardConsoleOperator(['competition.record-results'], 'admin.attn-comp.test');
    $this->withBrand($this->b);
    compAttnDispute($this->side, '2026-11-21 19:58:00');
    Feature::for($this->b)->deactivate(app(ModuleGate::class)->featureName('competition'));

    expect(dashboardAttentionFor($reader, 'admin.attn-comp.test'))->toBe([]);
});

it('says nothing when no tournament has an open dispute or score', function (): void {
    [, $reader] = dashboardConsoleOperator(['competition.record-results'], 'admin.attn-comp.test');

    expect(dashboardAttentionFor($reader, 'admin.attn-comp.test'))->toBe([]);
});

it('offers no competition line to a console user without record-results', function (): void {
    [, $user] = dashboardConsoleOperator(['competition.view-competitions'], 'admin.attn-comp.test');
    $this->withBrand($this->a);
    compAttnDispute($this->cup, '2026-11-21 19:40:00');

    $this->actingAs($user)->get('http://admin.attn-comp.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('attentionOffered', false));
    app()->forgetScopedInstances();

    expect(dashboardAttentionFor($user, 'admin.attn-comp.test'))->toBe([]);
});
