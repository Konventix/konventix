<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\Community\Actions\RecordGameLine;
use Konventix\Community\Enums\MessageSource;
use Konventix\Community\Events\CompetitionRoomMessagePosted;
use Konventix\Community\Events\MatchRoomMessagePosted;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\GameOps\Events\MinecraftChatReceived;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Laravel\Pennant\Feature;

/**
 * GameOps' `MinecraftChatReceived` becomes a `game` line in the server's
 * competition room (#760, D-GOP-22), once however often it is redelivered,
 * under the in-game name and with no account. A closed room, a brand without
 * Community and a failing write take nothing out loud.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    ['competition' => $this->competition] = chatBridgeMatch($this->brand);
});

/** @param array<string, mixed> $overrides */
function minecraftChatEvent(string $competitionId, string $brandId, array $overrides = []): MinecraftChatReceived
{
    return new MinecraftChatReceived(...[
        'brandId' => $brandId,
        'competitionId' => $competitionId,
        'serverId' => '01JSERVER00000000000000000',
        'lineId' => str_repeat('a', 32),
        'playerName' => 'Steve',
        'message' => 'gg wp',
        'saidAt' => '2026-11-21T18:30:00.000000+00:00',
        ...$overrides,
    ]);
}

/** @return list<Message> */
function minecraftChatLines(string $competitionId): array
{
    return Message::withoutBrandScope()
        ->whereIn('room_id', Room::withoutBrandScope()
            ->where('subject_type', RoomSubjectKind::Competition->value)
            ->where('subject_id', $competitionId)
            ->select('id'))
        ->orderBy('id')
        ->get()
        ->all();
}

it('writes a game line into the competition room once, however often the event is redelivered', function (): void {
    event(minecraftChatEvent($this->competition->id, $this->brand->getKey()));
    event(minecraftChatEvent($this->competition->id, $this->brand->getKey()));

    $lines = minecraftChatLines($this->competition->id);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]->source)->toBe(MessageSource::Game)
        ->and($lines[0]->author_user_id)->toBeNull()
        ->and($lines[0]->author_label)->toBe('Steve')
        ->and($lines[0]->body)->toBe('gg wp')
        ->and($lines[0]->dedupe_key)->toBe(hash('sha256', '01JSERVER00000000000000000|'.str_repeat('a', 32)));
});

it('keeps two different line ids, even with the same words', function (): void {
    event(minecraftChatEvent($this->competition->id, $this->brand->getKey()));
    event(minecraftChatEvent($this->competition->id, $this->brand->getKey(), ['lineId' => str_repeat('b', 32)]));

    expect(array_map(fn (Message $m): string => $m->body, minecraftChatLines($this->competition->id)))->toBe(['gg wp', 'gg wp']);
});

it('is never announced back into a game', function (): void {
    Event::fake([CompetitionRoomMessagePosted::class, MatchRoomMessagePosted::class]);

    event(minecraftChatEvent($this->competition->id, $this->brand->getKey()));

    Event::assertNotDispatched(CompetitionRoomMessagePosted::class);
    Event::assertNotDispatched(MatchRoomMessagePosted::class);
});

it('writes nothing for a competition of another brand, a closed room, or a brand without Community', function (): void {
    event(minecraftChatEvent($this->competition->id, (string) Str::ulid()));
    expect(minecraftChatLines($this->competition->id))->toBe([]);

    event(minecraftChatEvent($this->competition->id, $this->brand->getKey()));
    Room::withoutBrandScope()->where('subject_id', $this->competition->id)->sole()->forceFill(['subject_closed_at' => now()])->save();
    event(minecraftChatEvent($this->competition->id, $this->brand->getKey(), ['lineId' => str_repeat('c', 32)]));
    expect(minecraftChatLines($this->competition->id))->toHaveCount(1);

    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('community'));
    event(minecraftChatEvent($this->competition->id, $this->brand->getKey(), ['lineId' => str_repeat('d', 32)]));
    expect(minecraftChatLines($this->competition->id))->toHaveCount(1);
});

it('swallows a failing write and logs only the competition and the exception class', function (): void {
    Log::spy();
    app()->bind(RecordGameLine::class, static fn () => throw new RuntimeException('SQL with the words secret-chat-text'));

    event(minecraftChatEvent($this->competition->id, $this->brand->getKey(), ['message' => 'secret-chat-text']));

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => $message === 'game_ops.minecraft_chat.record_failed'
        && $context === ['competition_id' => $this->competition->id, 'exception' => RuntimeException::class])->once();
});
