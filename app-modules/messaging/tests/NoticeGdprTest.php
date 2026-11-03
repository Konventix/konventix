<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Messaging\Gdpr\MessagingGdprHandler;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Models\NoticeStageRun;

/*
 * The notice chains in a subject request (#649 AP4): a staff account is a
 * chain stage member, a notice group member, in the reached stages' notified
 * and skipped lists, and the one who acknowledged a notice. Erasure takes the
 * account out of all four and keeps the rest; the export lists them.
 */

beforeEach(function (): void {
    messagingNoticeFixtures();
    $this->travelTo(CarbonImmutable::parse('2026-10-14 10:00:00', 'UTC'));
    $this->person = (string) Str::ulid();
    $this->other = (string) Str::ulid();
    $this->operatorId = (string) Str::ulid();
    $this->stage = messagingChainStage($this->operatorId, 2, [$this->person, $this->other], delay: 30);
    $this->group = messagingNoticeGroup($this->operatorId, 'Nachtschicht', [$this->person, $this->other]);
    $this->notice = Notice::query()->create([
        'notice_type' => 'messaging-test.incident', 'operator_id' => $this->operatorId, 'brand_id' => null,
        'subject_type' => 'messaging-test.thing', 'subject_id' => (string) Str::ulid(), 'dedupe_key' => 'gdpr',
        'delivery_mode' => 'chain', 'stage_reached' => 2, 'payload' => [],
        'acknowledged_at' => now(), 'acknowledged_by_user_id' => $this->person,
    ]);
    $this->notified = NoticeStageRun::query()->create([
        'notice_id' => $this->notice->id, 'stage_position' => 1, 'notified_user_ids' => [$this->person, $this->other],
        'skipped_user_ids' => [], 'reached_at' => now(),
    ]);
    $this->skipped = NoticeStageRun::query()->create([
        'notice_id' => $this->notice->id, 'stage_position' => 2, 'notified_user_ids' => [$this->other],
        'skipped_user_ids' => [$this->person], 'reached_at' => now()->addMinutes(30),
    ]);
});

it('exports the person\'s chain memberships, reached stages and acknowledgements', function (): void {
    $export = (new MessagingGdprHandler)->exportFor(SubjectRef::forUser($this->person));

    expect($export['notice_chain_stages'])->toBe([['notice_type' => 'messaging-test.incident', 'stage' => 2]])
        ->and($export['notice_groups'])->toBe([['name' => 'Nachtschicht']])
        ->and($export['notices_reached'])->toBe([
            ['notice_type' => 'messaging-test.incident', 'stage' => 1, 'reached_at' => '2026-10-14T10:00:00+00:00', 'notified' => true],
            ['notice_type' => 'messaging-test.incident', 'stage' => 2, 'reached_at' => '2026-10-14T10:30:00+00:00', 'notified' => false],
        ])
        ->and($export['notices_acknowledged'])->toBe([['notice_type' => 'messaging-test.incident', 'acknowledged_at' => '2026-10-14T10:00:00+00:00']])
        // Never another person's id.
        ->and(json_encode($export))->not->toContain($this->other);
});

it('exports empty notice lists for a person the chains never named', function (): void {
    $export = (new MessagingGdprHandler)->exportFor(SubjectRef::forUser((string) Str::ulid()));

    expect($export['notice_chain_stages'])->toBe([])
        ->and($export['notice_groups'])->toBe([])
        ->and($export['notices_reached'])->toBe([])
        ->and($export['notices_acknowledged'])->toBe([]);
});

it('takes the person out of the chains and keeps the stages, the notice and the acknowledgement time', function (DeletionMode $mode): void {
    (new MessagingGdprHandler)->delete(SubjectRef::forUser($this->person), $mode);

    expect(DB::table('messaging_chain_stage_members')->where('stage_id', $this->stage->id)->pluck('user_id')->all())->toBe([$this->other])
        ->and(DB::table('messaging_notice_group_members')->where('group_id', $this->group->id)->pluck('user_id')->all())->toBe([$this->other])
        ->and($this->notified->refresh()->notified_user_ids)->toBe([$this->other])
        ->and($this->skipped->refresh()->notified_user_ids)->toBe([$this->other])
        ->and($this->skipped->skipped_user_ids)->toBe([])
        ->and($this->notice->refresh()->acknowledged_by_user_id)->toBeNull()
        ->and($this->notice->acknowledged_at?->toIso8601String())->toBe('2026-10-14T10:00:00+00:00')
        ->and($this->stage->exists && DB::table('messaging_chain_stages')->where('id', $this->stage->id)->exists())->toBeTrue();

    // Idempotent: a second run finds nothing left to take out.
    (new MessagingGdprHandler)->delete(SubjectRef::forUser($this->person), $mode);

    expect((new MessagingGdprHandler)->exportFor(SubjectRef::forUser($this->person))['notices_reached'])->toBe([]);
})->with([DeletionMode::Erase, DeletionMode::Anonymize]);

it('leaves the chains alone for an address-only subject', function (): void {
    (new MessagingGdprHandler)->delete(SubjectRef::forEmail('someone@example.test'), DeletionMode::Erase);

    expect(DB::table('messaging_chain_stage_members')->count())->toBe(2)
        ->and($this->notice->refresh()->acknowledged_by_user_id)->toBe($this->person);
});
