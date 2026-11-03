<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Messaging\Models\ChainStage;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Models\NoticeStageRun;
use Konventix\Messaging\Notices\NoticeReach;
use Konventix\Support\Actions\PurgeSupportRequests;
use Konventix\Support\Enums\MessageVisibility;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Models\SupportRequestMessage;
use Konventix\Support\Notices\RequestNoticeSubject;

/*
 * The escalation's storage (#464). Since #649 AP4 it is the request's notice
 * on Messaging's chains — one notice per request, its stage runs, the
 * operator's chain for Support's type and the notice groups — so the keys
 * asserted here are those tables', and the request keeps only its own
 * reactions.
 */

function supportReactionMessage(SupportRequest $request, ?string $author, MessageVisibility $visibility = MessageVisibility::External): void
{
    SupportRequestMessage::query()->create([
        'support_request_id' => $request->getKey(),
        'author_user_id' => $author,
        'visibility' => $visibility,
        'body' => 'text',
    ]);
}

it('starts a request with no escalation state', function (): void {
    $request = SupportRequest::factory()->create()->refresh();

    expect(supportNotice($request))->toBeNull()
        ->and(supportEscalationReached($request))->toBe(0)
        ->and(supportEscalationClock($request))->toBeNull()
        ->and(supportStageRuns($request)->count())->toBe(0);
});

it('allows one escalation row per request and stage position', function (): void {
    $request = SupportRequest::factory()->create();

    supportEscalationRow($request, 1, []);
    supportEscalationRow($request, 2, []);

    expect(fn () => DB::transaction(fn () => supportEscalationRow($request, 1, [])))->toThrow(UniqueConstraintViolationException::class);
});

it('raises one notice per request, however often it is opened (D-ESC-10)', function (): void {
    $request = SupportRequest::factory()->create();
    supportEscalationNotice($request);

    expect(fn () => DB::transaction(fn () => Notice::query()->create([
        'notice_type' => RequestNoticeSubject::TYPE, 'operator_id' => (string) Str::ulid(), 'brand_id' => null,
        'subject_type' => RequestNoticeSubject::SUBJECT_TYPE, 'subject_id' => (string) $request->getKey(),
        'dedupe_key' => RequestNoticeSubject::dedupeKey((string) $request->getKey()), 'delivery_mode' => 'chain', 'payload' => [],
    ])))->toThrow(UniqueConstraintViolationException::class);
});

it('stores the id lists as json arrays', function (): void {
    $request = SupportRequest::factory()->create();
    $a = (string) Str::ulid();

    $row = supportEscalationRow($request, 1, [$a])->refresh();

    expect($row->notified_user_ids)->toBe([$a])->and($row->skipped_user_ids)->toBe([]);
});

it('deletes escalation rows with their request, including through the retention purge', function (): void {
    $request = SupportRequest::factory()->closedAt(now()->subDays(200))->create();
    $kept = SupportRequest::factory()->create();
    supportEscalationRow($request, 1, [(string) Str::ulid()]);
    supportEscalationRow($kept, 1, [(string) Str::ulid()]);

    app(PurgeSupportRequests::class)->handle();

    expect(supportNotice($request))->toBeNull()
        ->and(NoticeStageRun::query()->count())->toBe(1)
        ->and(supportNotice($kept))->not->toBeNull();
});

it('deletes the members of a stage with the stage', function (): void {
    $stage = supportEscalationStage((string) Str::ulid(), 1, [(string) Str::ulid()]);

    $stage->delete();

    expect(DB::table('messaging_chain_stage_members')->count())->toBe(0);
});

it('keeps stage positions unique per operator', function (): void {
    $operatorId = (string) Str::ulid();
    supportEscalationStage($operatorId, 1, []);

    // A savepoint: Postgres aborts the surrounding test transaction on a violation.
    expect(fn () => DB::transaction(fn () => supportEscalationStage($operatorId, 1, [])))
        ->toThrow(UniqueConstraintViolationException::class);

    // Another operator may use the same position.
    supportEscalationStage((string) Str::ulid(), 1, []);
    expect(ChainStage::query()->where('notice_type', RequestNoticeSubject::TYPE)->count())->toBe(2);
});

describe('hasReaction (D-ESC-05)', function (): void {
    it('is false for an untouched received request', function (): void {
        expect(SupportRequest::factory()->create()->hasReaction())->toBeFalse();
    });

    it('is true once seen, assigned, or moved out of received', function (array $attributes): void {
        expect(SupportRequest::factory()->create($attributes)->hasReaction())->toBeTrue();
    })->with([
        'seen' => [['seen_at' => '2026-10-14 10:00:00']],
        'assigned' => [['assigned_to_user_id' => '01K5MZ6V4N8YQ2W3J7R9T1X0AB']],
        'state' => [['state' => SupportRequestState::InProgress]],
    ]);

    it('is true for a staff message, internal or external, on a guest request', function (MessageVisibility $visibility): void {
        $request = SupportRequest::factory()->byGuest('guest@example.test')->create();
        supportReactionMessage($request, (string) Str::ulid(), $visibility);

        expect($request->hasReaction())->toBeTrue();
    })->with([MessageVisibility::External, MessageVisibility::Internal]);

    it('is false for the reporter’s own messages, guest or account', function (): void {
        $guest = SupportRequest::factory()->byGuest('guest@example.test')->create();
        supportReactionMessage($guest, null);

        $reporterId = (string) Str::ulid();
        $account = SupportRequest::factory()->byUser($reporterId)->create();
        supportReactionMessage($account, $reporterId);

        expect($guest->hasReaction())->toBeFalse()->and($account->hasReaction())->toBeFalse();
    });

    it('is true for a staff message on an account request', function (): void {
        $account = SupportRequest::factory()->byUser((string) Str::ulid())->create();
        supportReactionMessage($account, (string) Str::ulid());

        expect($account->hasReaction())->toBeTrue();
    });
});

it('selects only requests whose next stage is due', function (): void {
    supportEscalationNotice(SupportRequest::factory()->create(), clock: now()->subMinute()->toImmutable());
    supportEscalationNotice(SupportRequest::factory()->create(), clock: now()->addMinute()->toImmutable());
    supportEscalationNotice(SupportRequest::factory()->create());

    expect(Notice::query()->due(now()->toImmutable())->where('notice_type', RequestNoticeSubject::TYPE)->count())->toBe(1);
});

it('knows when a request awaits its first stage', function (): void {
    $request = SupportRequest::factory()->create();
    $awaits = fn (): bool => app(NoticeReach::class)
        ->progressOf(RequestNoticeSubject::TYPE, RequestNoticeSubject::SUBJECT_TYPE, (string) $request->getKey())
        ?->awaitsFirstStage() ?? false;

    expect($awaits())->toBeFalse();

    supportEscalationNotice($request, stageReached: 0, clock: now()->addMinutes(5)->toImmutable());
    expect($awaits())->toBeTrue();

    supportEscalationNotice($request, stageReached: 0, clock: null);
    expect($awaits())->toBeFalse();

    supportEscalationNotice($request, stageReached: 1, clock: now()->addMinutes(5)->toImmutable());
    supportEscalationRow($request, 1, []);
    expect($awaits())->toBeFalse();
});

it('deletes a group\'s members and stage links with the group, and keeps the stage', function (): void {
    $operator = (string) Str::ulid();
    $stage = supportEscalationStage($operator, 1, [$person = (string) Str::ulid()]);
    $group = supportEscalationGroup($operator, 'Technik', [(string) Str::ulid()]);
    DB::table('messaging_chain_stage_groups')->insert(['stage_id' => $stage->getKey(), 'group_id' => $group->getKey()]);

    $group->delete();

    expect(DB::table('messaging_notice_group_members')->count())->toBe(0)
        ->and(DB::table('messaging_chain_stage_groups')->count())->toBe(0)
        ->and(ChainStage::query()->whereKey($stage->getKey())->exists())->toBeTrue()
        ->and(DB::table('messaging_chain_stage_members')->where('stage_id', $stage->getKey())->pluck('user_id')->all())->toBe([$person]);
});

it('keeps group names unique per operator', function (): void {
    $operator = (string) Str::ulid();
    supportEscalationGroup($operator, 'Technik');

    supportEscalationGroup((string) Str::ulid(), 'Technik');

    expect(fn () => supportEscalationGroup($operator, 'Technik'))->toThrow(UniqueConstraintViolationException::class);
});
