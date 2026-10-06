<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Konventix\Community\Actions\RecordGameLine;
use Konventix\Community\Enums\MessageSource;
use Konventix\Community\Events\MatchRoomMessagePosted;
use Konventix\Community\Events\RoomLineRecorded;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\GameOps\Events\GameChatReceived;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Laravel\Pennant\Feature;

/**
 * GameOps' `GameChatReceived` becomes a `game` line in the match room
 * (spec A3.3, A4.1). Redelivery stores nothing twice (Review Focus 3: the
 * dedupe key is the session, the instant and the text); a closed room and a
 * brand without Community take nothing.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    ['match' => $this->match, 'sides' => $this->sides] = chatBridgeMatch($this->brand);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function gameChatLineEvent(CompetitionMatch $match, array $overrides = []): GameChatReceived
{
    return new GameChatReceived(...[
        'matchId' => $match->id,
        'brandId' => $match->brand_id,
        'sessionId' => '01JSESSION0000000000000000',
        'userId' => null,
        'playerName' => 'alpha1',
        'message' => 'glhf',
        'saidAt' => '2026-11-21T18:30:00.000000+00:00',
        ...$overrides,
    ]);
}

/**
 * @return Collection<int, Message>
 */
function gameChatLines(CompetitionMatch $match): Collection
{
    return Message::withoutBrandScope()
        ->whereIn('room_id', Room::withoutBrandScope()
            ->where('subject_type', RoomSubjectKind::MatchRoom->value)
            ->where('subject_id', $match->id)
            ->select('id'))
        ->orderBy('id')
        ->get();
}

it('writes a game line into the match room once, however often the event is redelivered', function (): void {
    event(gameChatLineEvent($this->match));
    event(gameChatLineEvent($this->match));

    $lines = gameChatLines($this->match);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]->source)->toBe(MessageSource::Game)
        ->and($lines[0]->author_user_id)->toBeNull()
        ->and($lines[0]->author_label)->toBe('alpha1')
        ->and($lines[0]->body)->toBe('glhf')
        ->and($lines[0]->dedupe_key)->toBe(hash('sha256', '01JSESSION0000000000000000|2026-11-21T18:30:00.000000+00:00|glhf'));
});

it('keeps two different lines said at the same instant, and the same text said twice', function (): void {
    event(gameChatLineEvent($this->match, ['message' => 'gl']));
    event(gameChatLineEvent($this->match, ['message' => 'hf']));
    event(gameChatLineEvent($this->match, ['message' => 'gl', 'saidAt' => '2026-11-21T18:30:04.000000+00:00']));

    expect(gameChatLines($this->match)->pluck('body')->all())->toBe(['gl', 'hf', 'gl']);
});

it('announces a game line as RoomLineRecorded with source game, never as MatchRoomMessagePosted', function (): void {
    Event::fake([RoomLineRecorded::class, MatchRoomMessagePosted::class]);

    event(gameChatLineEvent($this->match));

    Event::assertDispatched(RoomLineRecorded::class, fn (RoomLineRecorded $recorded): bool => $recorded->source === 'game');
    Event::assertNotDispatched(MatchRoomMessagePosted::class);
});

it('keeps the linked account on the line', function (): void {
    event(gameChatLineEvent($this->match, ['userId' => $this->sides[1]->getKey()]));

    expect(gameChatLines($this->match)->sole()->author_user_id)->toBe($this->sides[1]->getKey());
});

it('keeps the in-game name only for a player without a linked account', function (): void {
    event(gameChatLineEvent($this->match, ['userId' => $this->sides[1]->getKey(), 'playerName' => 'linked-nick', 'message' => 'linked']));
    event(gameChatLineEvent($this->match, ['playerName' => 'stranger', 'message' => 'unlinked']));

    $lines = gameChatLines($this->match)->keyBy('body');

    expect($lines['linked']->author_label)->toBeNull()
        ->and($lines['unlinked']->author_label)->toBe('stranger');
});

it('drops a line once the match itself has ended, and counts only stored lines', function (): void {
    event(gameChatLineEvent($this->match));

    Room::withoutBrandScope()->where('subject_id', $this->match->id)->sole()->forceFill(['subject_closed_at' => now()])->save();

    event(gameChatLineEvent($this->match, ['message' => 'after the whistle', 'saidAt' => '2026-11-21T19:30:00.000000+00:00']));

    expect(gameChatLines($this->match)->pluck('body')->all())->toBe(['glhf'])
        ->and(gameOpsMetricsRendered())->toContain('konventix_community_room_lines_total{kind="match",source="game"} 1');
});

it('drops a line that arrives after the room closed', function (): void {
    event(gameChatLineEvent($this->match));

    Room::withoutBrandScope()->where('subject_id', $this->match->id)->sole()->forceFill(['closed_at' => now()])->save();

    event(gameChatLineEvent($this->match, ['message' => 'too late', 'saidAt' => '2026-11-21T19:30:00.000000+00:00']));

    expect(gameChatLines($this->match)->pluck('body')->all())->toBe(['glhf']);
});

it('does nothing while community is off for the brand', function (): void {
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('community'));

    event(gameChatLineEvent($this->match));

    expect(gameChatLines($this->match))->toHaveCount(0);
});

it('swallows a failing write, logs only the match and the exception class, and stores nothing', function (): void {
    Log::spy();
    app()->bind(RecordGameLine::class, static fn () => throw new RuntimeException('SQL with the words secret-chat-text'));

    event(gameChatLineEvent($this->match, ['message' => 'secret-chat-text']));

    expect(gameChatLines($this->match))->toHaveCount(0);

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'game_ops.chat.record_failed'
        && $context === ['match_id' => $this->match->id, 'exception' => RuntimeException::class]);
});
