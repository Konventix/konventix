<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Support\Actions\PurgeSupportRequests;
use Konventix\Support\Enums\MessageVisibility;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Models\SupportEscalationStage;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Models\SupportRequestEscalation;
use Konventix\Support\Models\SupportRequestMessage;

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

    expect($request->escalation_stage)->toBe(0)
        ->and($request->next_escalation_at)->toBeNull()
        ->and($request->escalations)->toHaveCount(0);
});

it('allows one escalation row per request and stage position', function (): void {
    $request = SupportRequest::factory()->create();
    $row = ['support_request_id' => $request->getKey(), 'stage_position' => 1, 'notified_user_ids' => [], 'skipped_user_ids' => [], 'escalated_at' => now()];

    SupportRequestEscalation::query()->create($row);
    SupportRequestEscalation::query()->create([...$row, 'stage_position' => 2]);

    expect(fn () => SupportRequestEscalation::query()->create($row))->toThrow(UniqueConstraintViolationException::class);
});

it('stores the id lists as json arrays', function (): void {
    $request = SupportRequest::factory()->create();
    $a = (string) Str::ulid();

    $row = SupportRequestEscalation::query()->create([
        'support_request_id' => $request->getKey(), 'stage_position' => 1,
        'notified_user_ids' => [$a], 'skipped_user_ids' => [], 'escalated_at' => now(),
    ])->refresh();

    expect($row->notified_user_ids)->toBe([$a])->and($row->skipped_user_ids)->toBe([]);
});

it('deletes escalation rows with their request, including through the retention purge', function (): void {
    $request = SupportRequest::factory()->closedAt(now()->subDays(200))->create();
    SupportRequestEscalation::factory()->create(['support_request_id' => $request->getKey()]);

    app(PurgeSupportRequests::class)->handle();

    expect(SupportRequestEscalation::query()->count())->toBe(0);
});

it('deletes the members of a stage with the stage', function (): void {
    $stage = SupportEscalationStage::factory()->create();
    DB::table('support_escalation_stage_members')->insert(['stage_id' => $stage->getKey(), 'user_id' => (string) Str::ulid()]);

    $stage->delete();

    expect(DB::table('support_escalation_stage_members')->count())->toBe(0);
});

it('keeps stage positions unique per operator', function (): void {
    $operatorId = (string) Str::ulid();
    SupportEscalationStage::factory()->create(['operator_id' => $operatorId, 'position' => 1]);

    // A savepoint: Postgres aborts the surrounding test transaction on a violation.
    expect(fn () => DB::transaction(fn () => SupportEscalationStage::factory()->create(['operator_id' => $operatorId, 'position' => 1])))
        ->toThrow(UniqueConstraintViolationException::class);

    // Another operator may use the same position.
    SupportEscalationStage::factory()->create(['operator_id' => (string) Str::ulid(), 'position' => 1]);
    expect(SupportEscalationStage::query()->count())->toBe(2);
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
    SupportRequest::factory()->create(['next_escalation_at' => now()->subMinute()]);
    SupportRequest::factory()->create(['next_escalation_at' => now()->addMinute()]);
    SupportRequest::factory()->create();

    expect(SupportRequest::query()->escalationDue(now())->count())->toBe(1);
});

it('knows when a request awaits its first stage', function (): void {
    $request = SupportRequest::factory()->create();

    expect($request->forceFill(['escalation_stage' => 0, 'next_escalation_at' => now()->addMinutes(5)])->awaitsFirstStage())->toBeTrue()
        ->and($request->forceFill(['escalation_stage' => 0, 'next_escalation_at' => null])->awaitsFirstStage())->toBeFalse()
        ->and($request->forceFill(['escalation_stage' => 1, 'next_escalation_at' => now()->addMinutes(5)])->awaitsFirstStage())->toBeFalse();
});

it('deletes a group\'s members and stage links with the group, and keeps the stage', function (): void {
    $operator = (string) Str::ulid();
    $stage = supportEscalationStage($operator, 1, [$person = (string) Str::ulid()]);
    $group = supportEscalationGroup($operator, 'Technik', [(string) Str::ulid()]);
    DB::table('support_escalation_stage_groups')->insert(['stage_id' => $stage->getKey(), 'group_id' => $group->getKey()]);

    $group->delete();

    expect(DB::table('support_escalation_group_members')->count())->toBe(0)
        ->and(DB::table('support_escalation_stage_groups')->count())->toBe(0)
        ->and(SupportEscalationStage::query()->whereKey($stage->getKey())->exists())->toBeTrue()
        ->and(DB::table('support_escalation_stage_members')->where('stage_id', $stage->getKey())->pluck('user_id')->all())->toBe([$person]);
});

it('keeps group names unique per operator', function (): void {
    $operator = (string) Str::ulid();
    supportEscalationGroup($operator, 'Technik');

    supportEscalationGroup((string) Str::ulid(), 'Technik');

    expect(fn () => supportEscalationGroup($operator, 'Technik'))->toThrow(UniqueConstraintViolationException::class);
});
