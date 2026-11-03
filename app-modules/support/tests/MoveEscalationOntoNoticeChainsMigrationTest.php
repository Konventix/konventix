<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Konventix\Messaging\Models\ChainStage;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Models\NoticeGroup;
use Konventix\Messaging\Notices\NoticeStates;
use Konventix\Platform\Models\Brand;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Notices\RequestNoticeSubject;

/*
 * The data migration of #649 AP4: 0.36's escalation — groups, stages, the
 * reached stages and the pending clocks — copied onto Messaging's chains so
 * the timelines stay visible and in-flight requests keep escalating, exactly
 * once. The test database is migrated empty; each test writes 0.36's rows
 * and runs the migration again, which it must survive (idempotent).
 */

function supportMoveMigration(): Migration
{
    return require base_path('app-modules/support/database/migrations/2026_11_03_120000_move_support_escalation_onto_notice_chains.php');
}

function supportLegacyClock(SupportRequest $request, int $stage, ?CarbonImmutable $next): void
{
    DB::table('support_requests')->where('id', $request->getKey())->update(['escalation_stage' => $stage, 'next_escalation_at' => $next]);
}

beforeEach(function (): void {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-10-14 10:00:00', 'UTC'));
    $this->operator = supportOperator('admin.move-escalation.test');
    $this->operatorId = (string) $this->operator->getKey();
    $this->brand = Brand::factory()->for($this->operator)->create();
    $this->a = supportEscalationDesk($this->brand->id, 'Desk A');
    $this->b = supportEscalationDesk($this->brand->id, 'Desk B');
    $this->c = supportEscalationDesk($this->brand->id, 'Desk C');
});

it('copies the groups and the stages into the chain for Support\'s type', function (): void {
    $group = supportLegacyGroup($this->operatorId, 'Technik', [$this->b->id, $this->c->id]);
    $one = supportLegacyStage($this->operatorId, 1, [$this->a->id], delay: 5);
    $two = supportLegacyStage($this->operatorId, 2, [], delay: 30, pause: true, groupIds: [$group], roleKeys: ['default:support.desk']);

    supportMoveMigration()->up();

    $stages = ChainStage::query()->where('operator_id', $this->operatorId)->where('notice_type', RequestNoticeSubject::TYPE)->orderBy('position')->get();

    expect($stages->pluck('id')->all())->toBe([$one, $two])
        ->and($stages->map(fn (ChainStage $s): array => [$s->position, $s->delay_minutes, $s->pause_at_night, $s->brand_ids, $s->includes_on_call])->all())
        ->toBe([[1, 5, false, null, false], [2, 30, true, null, false]])
        ->and(DB::table('messaging_chain_stage_members')->where('stage_id', $one)->pluck('user_id')->all())->toBe([$this->a->id])
        ->and(DB::table('messaging_chain_stage_roles')->where('stage_id', $two)->pluck('role_key')->all())->toBe(['default:support.desk'])
        ->and(DB::table('messaging_chain_stage_groups')->where('stage_id', $two)->pluck('group_id')->all())->toBe([$group])
        ->and(NoticeGroup::query()->findOrFail($group)->name)->toBe('Technik')
        ->and(DB::table('messaging_notice_group_members')->where('group_id', $group)->pluck('user_id')->all())->toEqualCanonicalizing([$this->b->id, $this->c->id]);
});

it('keeps a chain the operator already set up, and merges a group of the same name', function (): void {
    $existing = supportEscalationGroup($this->operatorId, 'technik', [$this->a->id]);
    supportEscalationStage($this->operatorId, 1, [$this->c->id]);
    $legacyGroup = supportLegacyGroup($this->operatorId, 'Technik', [$this->b->id]);
    supportLegacyStage($this->operatorId, 1, [$this->a->id], groupIds: [$legacyGroup]);
    supportLegacyStage($this->operatorId, 2, [$this->b->id], delay: 30);

    supportMoveMigration()->up();

    expect(ChainStage::query()->where('operator_id', $this->operatorId)->where('notice_type', RequestNoticeSubject::TYPE)->count())->toBe(1)
        ->and(NoticeGroup::query()->where('operator_id', $this->operatorId)->count())->toBe(1)
        ->and(DB::table('messaging_notice_group_members')->where('group_id', $existing->id)->pluck('user_id')->all())->toEqualCanonicalizing([$this->a->id, $this->b->id]);
});

it('turns each escalated request into a notice whose timeline stays visible', function (): void {
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create(['created_at' => now()->subHour()]);
    $console = SupportRequest::factory()->create();
    $untouched = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $run = supportLegacyEscalation($request, 1, [$this->a->id], skipped: [$this->c->id], at: now()->subHour()->toImmutable());
    supportLegacyClock($request, 1, null);
    supportLegacyEscalation($console, 1, [$this->a->id]);
    supportLegacyClock($console, 1, null);

    supportMoveMigration()->up();

    $notice = supportNotice($request);
    $timeline = app(NoticeStates::class)->timelinesOf(RequestNoticeSubject::SUBJECT_TYPE, (string) $request->getKey(), $this->a->id);

    expect($notice->operator_id)->toBe($this->operatorId)
        ->and($notice->brand_id)->toBe($this->brand->id)
        ->and($notice->dedupe_key)->toBe(RequestNoticeSubject::dedupeKey((string) $request->getKey()))
        ->and($notice->created_at->equalTo(now()->subHour()))->toBeTrue()
        ->and($notice->payload)->toBe(['reference' => $request->reference()])
        ->and(supportStageRuns($request)->sole()->id)->toBe($run)
        ->and($timeline)->toHaveCount(1)
        ->and($timeline[0]->stages[0]->notified)->toBe([$this->a->name])
        ->and($timeline[0]->stages[0]->skipped)->toBe([$this->c->name])
        ->and($timeline[0]->stages[0]->reachedAt)->toBe(now()->subHour()->toIso8601String())
        // A console filing belongs to the instance's operator behind its oldest brand (ADR-0001).
        ->and(supportNotice($console)->brand_id)->toBeNull()
        ->and(supportNotice($console)->operator_id)->toBe((string) Brand::query()->oldest('created_at')->value('operator_id'))
        ->and(supportNotice($untouched))->toBeNull();
});

it('carries an in-flight clock over, so the request escalates exactly once more', function (): void {
    supportLegacyStage($this->operatorId, 1, [$this->a->id]);
    supportLegacyStage($this->operatorId, 2, [$this->b->id], delay: 30);
    supportLegacyStage($this->operatorId, 3, [$this->c->id], delay: 240);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    supportLegacyEscalation($request, 1, [$this->a->id]);
    supportLegacyClock($request, 1, now()->addMinutes(30));
    $pending = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    supportLegacyClock($pending, 0, now()->addMinutes(5));

    supportMoveMigration()->up();

    expect(supportEscalationReached($request))->toBe(1)
        ->and(supportEscalationClock($request)?->toIso8601String())->toBe('2026-10-14T10:30:00+00:00')
        ->and(supportEscalationReached($pending))->toBe(0)
        ->and(supportEscalationClock($pending)?->toIso8601String())->toBe('2026-10-14T10:05:00+00:00')
        // The legacy clock moved: an old scheduler finds nothing due.
        ->and(DB::table('support_requests')->whereNotNull('next_escalation_at')->count())->toBe(0);

    $this->travelTo(now()->addMinutes(31));
    $this->artisan('messaging:advance-notices')->assertSuccessful();
    $this->artisan('messaging:advance-notices')->assertSuccessful();

    expect(supportStageRuns($request)->orderBy('stage_position')->pluck('stage_position')->all())->toBe([1, 2])
        ->and(supportStageRuns($request)->where('stage_position', 2)->sole()->notified_user_ids)->toBe([$this->b->id])
        ->and(supportEscalationClock($request)?->toIso8601String())->toBe('2026-10-14T14:31:00+00:00')
        ->and(supportStageRuns($pending)->sole()->stage_position)->toBe(1);
});

it('changes nothing when it runs a second time', function (): void {
    supportLegacyStage($this->operatorId, 1, [$this->a->id]);
    $group = supportLegacyGroup($this->operatorId, 'Technik', [$this->b->id]);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    supportLegacyEscalation($request, 1, [$this->a->id]);
    supportLegacyClock($request, 1, now()->addMinutes(30));

    supportMoveMigration()->up();
    $counts = fn (): array => [
        ChainStage::query()->count(),
        DB::table('messaging_chain_stage_members')->count(),
        NoticeGroup::query()->count(),
        DB::table('messaging_notice_group_members')->count(),
        Notice::query()->count(),
        supportStageRuns()->count(),
        supportEscalationClock($request)?->toIso8601String(),
    ];
    $first = $counts();

    supportMoveMigration()->up();

    expect($counts())->toBe($first)
        ->and($first[4])->toBe(1)
        ->and(NoticeGroup::query()->whereKey($group)->exists())->toBeTrue();
});

it('puts the clocks and the stages reached back on a rollback', function (): void {
    supportLegacyStage($this->operatorId, 1, [$this->a->id]);
    supportLegacyStage($this->operatorId, 2, [$this->b->id], delay: 30);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    supportLegacyEscalation($request, 1, [$this->a->id]);
    supportLegacyClock($request, 1, now()->addMinutes(30));
    supportMoveMigration()->up();
    // Under 0.37 stage 2 is reached and stage 3 does not exist.
    $this->travelTo(now()->addMinutes(31));
    $this->artisan('messaging:advance-notices')->assertSuccessful();

    supportMoveMigration()->down();

    expect(DB::table('support_requests')->where('id', $request->getKey())->value('escalation_stage'))->toBe(2)
        ->and(DB::table('support_request_escalations')->where('support_request_id', $request->getKey())->orderBy('stage_position')->pluck('stage_position')->all())->toBe([1, 2])
        ->and(Notice::query()->where('notice_type', RequestNoticeSubject::TYPE)->count())->toBe(0)
        ->and(ChainStage::query()->where('notice_type', RequestNoticeSubject::TYPE)->count())->toBe(0);
});
