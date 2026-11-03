<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Identity\Actions\MergeUserAccounts;
use Konventix\Identity\Models\User;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Models\SupportRequestMessage;

/**
 * #285 (spec B8): the person's support requests and the replies they
 * wrote follow a merge, so the reporter still reaches their thread. The
 * desk's assignee stays, and so does the context snapshot taken at filing.
 */
it('moves requests and the person\'s own replies', function (): void {
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $desk = (string) Str::ulid();
    $request = SupportRequest::factory()->byUser($closed)->create(['assigned_to_user_id' => $desk]);
    $reply = SupportRequestMessage::factory()->for($request, 'request')->byUser($closed)->create();
    $deskReply = SupportRequestMessage::factory()->for($request, 'request')->byUser($desk)->create();

    $report = identityMergeDispatch($survivor, $closed);

    expect($request->refresh()->user_id)->toBe($survivor)
        ->and($request->assigned_to_user_id)->toBe($desk)
        ->and($reply->refresh()->author_user_id)->toBe($survivor)
        ->and($deskReply->refresh()->author_user_id)->toBe($desk)
        ->and(identityMergeLines($report, 'support'))->toBe([
            ['module' => 'support', 'what' => 'Support requests', 'count' => 1],
            ['module' => 'support', 'what' => 'Support messages written', 'count' => 1],
        ]);

    expect(identityMergeDispatch($survivor, $closed)->toArray())->toBe(['moved' => [], 'conflicts' => []]);
});

it('previews a merge without moving anything', function (): void {
    $survivor = User::factory()->create(['email' => 'kept@supportmerge.test']);
    $closed = User::factory()->create(['email' => 'closed@supportmerge.test']);
    $admin = User::factory()->create();
    $request = SupportRequest::factory()->byUser((string) $closed->getKey())->create();
    $reply = SupportRequestMessage::factory()->for($request, 'request')->byUser((string) $closed->getKey())->create();

    $report = app(MergeUserAccounts::class)->preview($survivor, 'closed@supportmerge.test', $admin);

    expect(identityMergeLines($report, 'support'))->toBe([
        ['module' => 'support', 'what' => 'Support requests', 'count' => 1],
        ['module' => 'support', 'what' => 'Support messages written', 'count' => 1],
    ])
        ->and($request->refresh()->user_id)->toBe((string) $closed->getKey())
        ->and($reply->refresh()->author_user_id)->toBe((string) $closed->getKey());
});

it('moves escalation stage membership and the reached-stage id lists of the rollback copy (#649 AP4)', function (): void {
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $other = (string) Str::ulid();
    $operator = (string) Str::ulid();
    $one = supportLegacyStage($operator, 1, [$closed, $other]);
    $two = supportLegacyStage($operator, 2, [$closed, $survivor]);
    $request = SupportRequest::factory()->create();
    $reached = supportLegacyEscalation($request, 1, [$closed, $other], skipped: [$closed]);
    $both = supportLegacyEscalation($request, 2, [$closed, $survivor]);

    identityMergeDispatch($survivor, $closed);

    $members = fn (string $stage): array => DB::table('support_escalation_stage_members')->where('stage_id', $stage)->pluck('user_id')->all();

    expect($members($one))->toEqualCanonicalizing([$survivor, $other])
        ->and($members($two))->toBe([$survivor])
        ->and(supportLegacyEscalationLists($reached)['notified'])->toEqualCanonicalizing([$survivor, $other])
        ->and(supportLegacyEscalationLists($reached)['skipped'])->toBe([$survivor])
        ->and(supportLegacyEscalationLists($both)['notified'])->toBe([$survivor]);

    expect(identityMergeDispatch($survivor, $closed)->toArray())->toBe(['moved' => [], 'conflicts' => []]);
});

it('moves escalation group membership of the rollback copy (#649 AP4)', function (): void {
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $other = (string) Str::ulid();
    $operator = (string) Str::ulid();
    $one = supportLegacyGroup($operator, 'One', [$closed, $other]);
    $two = supportLegacyGroup($operator, 'Two', [$closed, $survivor]);

    identityMergeDispatch($survivor, $closed);

    $members = fn (string $group): array => DB::table('support_escalation_group_members')->where('group_id', $group)->pluck('user_id')->all();

    expect($members($one))->toEqualCanonicalizing([$survivor, $other])
        ->and($members($two))->toBe([$survivor]);

    expect(identityMergeDispatch($survivor, $closed)->toArray())->toBe(['moved' => [], 'conflicts' => []]);
});

it('leaves the escalation on Messaging\'s chains to Messaging\'s merge listener (#649 AP4)', function (): void {
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $stage = supportEscalationStage((string) Str::ulid(), 1, [$closed]);
    $request = SupportRequest::factory()->create();
    $run = supportEscalationRow($request, 1, [$closed]);

    identityMergeDispatch($survivor, $closed);

    expect(DB::table('messaging_chain_stage_members')->where('stage_id', $stage->getKey())->pluck('user_id')->all())->toBe([$survivor])
        ->and($run->refresh()->notified_user_ids)->toBe([$survivor]);
});
