<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Competition\Actions\RecordMatchHistory;
use Konventix\Competition\Actions\ScheduleMatch;
use Konventix\Competition\Data\MatchHistoryPayload;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Events\MatchHistoryRecorded;

/**
 * Spec A3.4: every timeline entry is announced after commit, with sides as
 * slot positions and nothing that names a person — Community turns it into
 * a system line without ever reading Competition's tables.
 */
it('announces a history entry once, after commit, with side positions and no ids, notes or proofs', function (): void {
    $this->withBrand();
    Event::fake([MatchHistoryRecorded::class]);
    $scene = competitionRoomMatch();
    $match = $scene['match'];

    $entry = DB::transaction(fn () => app(RecordMatchHistory::class)->handle(
        $match,
        MatchHistoryKind::Reported,
        new MatchHistoryPayload(
            entrantId: $scene['entrantB']->id,
            scores: [1 => 1, 2 => 2],
            winnerEntrantId: $scene['entrantB']->id,
            note: 'Team Rot hat gecheatet',
            proofMediaId: (string) Str::ulid(),
        ),
        $scene['sideB']->id,
    ));

    Event::assertDispatchedTimes(MatchHistoryRecorded::class, 1);

    /** @var MatchHistoryRecorded $recorded */
    $recorded = Event::dispatched(MatchHistoryRecorded::class)->first()[0];

    expect($recorded->entryId)->toBe($entry->id)
        ->and($recorded->matchId)->toBe($match->id)
        ->and($recorded->competitionId)->toBe($match->competition_id)
        ->and($recorded->brandId)->toBe($match->brand_id)
        ->and($recorded->kind)->toBe('reported')
        ->and($recorded->params)->toBe(['side' => 2, 'scores' => [1 => 1, 2 => 2], 'winnerSide' => 2]);

    $encoded = (string) json_encode($recorded);

    foreach ([$scene['entrantA']->id, $scene['entrantB']->id, $scene['sideA']->id, $scene['sideB']->id, 'gecheatet'] as $needle) {
        expect($encoded)->not->toContain($needle);
    }
});

it('announces nothing when the write it records rolls back', function (): void {
    $this->withBrand();
    Event::fake([MatchHistoryRecorded::class]);
    $scene = competitionRoomMatch();

    try {
        DB::transaction(function () use ($scene): void {
            app(RecordMatchHistory::class)->handle($scene['match'], MatchHistoryKind::Started);

            throw new RuntimeException('The write this entry describes failed.');
        });
    } catch (RuntimeException) {
        // expected
    }

    Event::assertNotDispatched(MatchHistoryRecorded::class);
});

it('announces the entries the real flows write, a schedule with its time', function (): void {
    $this->withBrand();
    Event::fake([MatchHistoryRecorded::class]);
    $scene = competitionRoomMatch();
    $at = CarbonImmutable::parse('2026-11-20T14:00:00Z');

    app(ScheduleMatch::class)->handle($scene['match'], $at);

    Event::assertDispatched(MatchHistoryRecorded::class, fn (MatchHistoryRecorded $e): bool => $e->kind === 'scheduled'
        && $e->params === ['scheduledAt' => $at->toIso8601String()]);
});
