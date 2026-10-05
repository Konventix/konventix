<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Konventix\Competition\Hub\NextGamesCard;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Platform\Data\ActiveEventData;
use Konventix\Platform\Rooms\RoomActivity;
use Konventix\Platform\Rooms\RoomActivitySummary;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * Spec A6: each Next games row links to its match's chat and shows an unread
 * dot from the viewer's read markers, asked through Platform's
 * `RoomActivity` (ADR-0004) — Competition never reads Community's tables.
 */
function nextGamesChatEvent(string $eventId): ActiveEventData
{
    return new ActiveEventData(
        eventId: $eventId,
        eventSlug: null,
        eventName: 'SXLan',
        admissionId: (string) Str::ulid(),
        dayLabel: null,
        admittedAt: '2026-11-20T09:00:00+00:00',
        windowEndsAt: null,
        onSite: true,
    );
}

function nextGamesChatActivity(string $matchId, int $unread): RoomActivity
{
    return new class($matchId, $unread) implements RoomActivity
    {
        public function __construct(private readonly string $matchId, private readonly int $unread) {}

        public function summaries(RoomSubjectKind $kind, string $brandId, array $subjectIds, string $viewerUserId): array
        {
            return [$this->matchId => new RoomActivitySummary(
                subjectId: $this->matchId,
                roomId: (string) Str::ulid(),
                lastLineAt: CarbonImmutable::now(),
                preview: 'GL HF',
                unread: $this->unread,
                lastAuthorRole: 'side_b',
                waitingForDesk: false,
            )];
        }
    };
}

it('links a drawn match to its chat and marks it unread from the room activity', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    competitionPublicEvent($brand->getKey(), $scene['competition']->event_id);
    app()->instance(RoomActivity::class, nextGamesChatActivity($scene['match']->id, 2));
    $this->actingAs($scene['sideA']);

    $game = app(NextGamesCard::class)(nextGamesChatEvent($scene['competition']->event_id), $scene['sideA'])->games[0];

    expect($game->matchUrl)->not->toBe('')
        ->and($game->chatUrl)->toBe($game->matchUrl.'#chat')
        ->and($game->unread)->toBeTrue();

    app()->instance(RoomActivity::class, nextGamesChatActivity($scene['match']->id, 0));

    expect(app(NextGamesCard::class)(nextGamesChatEvent($scene['competition']->event_id), $scene['sideA'])->games[0]->unread)->toBeFalse();
});

dataset('side to come', [
    'an empty slot' => [fn (string $matchId) => MatchSlot::query()->where('competition_match_id', $matchId)->where('position', 2)->update(['entrant_id' => null])],
    'a missing slot' => [fn (string $matchId) => MatchSlot::query()->where('competition_match_id', $matchId)->where('position', 2)->delete()],
]);

it('offers no chat while a side is still to come', function (Closure $leaveOpen): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    competitionPublicEvent($brand->getKey(), $scene['competition']->event_id);
    $leaveOpen($scene['match']->id);
    app()->instance(RoomActivity::class, nextGamesChatActivity($scene['match']->id, 0));
    $this->actingAs($scene['sideA']);

    $game = app(NextGamesCard::class)(nextGamesChatEvent($scene['competition']->event_id), $scene['sideA'])->games[0];

    expect($game->chatUrl)->toBeNull()
        ->and($game->unread)->toBeFalse();
})->with('side to come');

it('offers no chat while community is off for the brand: there is no room to link to', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    competitionPublicEvent($brand->getKey(), $scene['competition']->event_id);
    $this->actingAs($scene['sideA']);

    $game = app(NextGamesCard::class)(nextGamesChatEvent($scene['competition']->event_id), $scene['sideA'])->games[0];

    expect($game->matchUrl)->not->toBe('')
        ->and($game->chatUrl)->toBeNull()
        ->and($game->unread)->toBeFalse();

    $this->activateModule('community', $brand);

    expect(app(NextGamesCard::class)(nextGamesChatEvent($scene['competition']->event_id), $scene['sideA'])->games[0]->chatUrl)
        ->toBe($game->matchUrl.'#chat');
});
