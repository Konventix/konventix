<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Community\Broadcasting\RoomChannel;
use Konventix\Community\Enums\Permission as CommunityPermission;
use Konventix\Community\Models\Room;
use Konventix\Community\Rooms\RoomAccess;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Rooms\CompetitionRoomSubject;
use Konventix\Competition\Rooms\MatchRoomSubject;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Konventix\Platform\Rooms\RoomSubjectRegistry;

/**
 * Spec A3.2 (D-CHT-02/03) and Review Focus 1: who may read and write a
 * competition's and a match's room, asked of Competition through Platform's
 * registry by Community's own endpoints. Every refusal is a 404, and a
 * person who loses access is refused on the very next request.
 */
function matchRoomUrl(string $kind, string $subject, string $path = 'messages'): string
{
    return "/live/rooms/{$kind}/{$subject}/{$path}";
}

/**
 * Every participant surface refuses `$user` for the room of `$kind/$subject`:
 * history, post, heartbeat — and, when the room already exists, the channel.
 */
function matchRoomRefuses(User $user, string $kind, string $subject): void
{
    test()->actingAs($user)->getJson(matchRoomUrl($kind, $subject))->assertNotFound();
    test()->actingAs($user)->postJson(matchRoomUrl($kind, $subject), ['body' => 'Hallo?'])->assertNotFound();
    test()->actingAs($user)->postJson(matchRoomUrl($kind, $subject, 'presence'), ['status' => 'online'])->assertNotFound();

    $room = Room::withoutBrandScope()->where('subject_type', $kind)->where('subject_id', $subject)->first();

    if ($room !== null) {
        expect((new RoomChannel)->join($user, $room->id))->toBeFalse();
    }
}

it('registers each room kind from the module that owns it', function (): void {
    $registry = app(RoomSubjectRegistry::class);

    expect($registry->find(RoomSubjectKind::Competition))->toBeInstanceOf(CompetitionRoomSubject::class)
        ->and($registry->find(RoomSubjectKind::MatchRoom))->toBeInstanceOf(MatchRoomSubject::class)
        ->and($registry->find(RoomSubjectKind::Competition)?->module())->toBe('competition')
        ->and($registry->find(RoomSubjectKind::Event)?->module())->toBe('community');
});

it('lets both sides and the desk read and write the match room, with their role, and nobody else', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    $matchId = $scene['match']->id;
    $desk = competitionRoomGrant(User::factory()->create(), $brand->getKey(), 'competition.record-results');
    $spectator = competitionRoomEntrant($scene['competition']);

    $this->actingAs($scene['sideA'])->getJson(matchRoomUrl('match', $matchId))
        ->assertOk()
        ->assertJsonPath('canWrite', true)
        ->assertJsonPath('readOnlyReason', null)
        ->assertJsonPath('viewerRole', 'side_a')
        ->assertJsonPath('kind', 'match');

    $this->actingAs($scene['sideB'])->getJson(matchRoomUrl('match', $matchId))->assertOk()->assertJsonPath('viewerRole', 'side_b');
    $this->actingAs($desk)->getJson(matchRoomUrl('match', $matchId))
        ->assertOk()
        ->assertJsonPath('viewerRole', 'staff')
        ->assertJsonPath('canModerate', true);

    $this->actingAs($scene['sideA'])->postJson(matchRoomUrl('match', $matchId), ['body' => 'GL HF'])->assertCreated();
    $this->actingAs($desk)->postJson(matchRoomUrl('match', $matchId), ['body' => 'Bitte auf Server 3'])->assertCreated();

    $room = Room::withoutBrandScope()->where('subject_type', 'match')->where('subject_id', $matchId)->sole();

    expect($room->event_id)->toBe($scene['competition']->event_id);

    $this->actingAs($scene['sideB'])->getJson(matchRoomUrl('match', $matchId))
        ->assertOk()
        ->assertJsonPath('roomId', $room->id)
        ->assertJsonPath('channel', RoomChannel::nameFor($room->id))
        ->assertJsonPath('canModerate', false)
        ->assertJsonCount(2, 'lines');

    $this->actingAs($scene['sideA']);
    expect((new RoomChannel)->join($scene['sideA'], $room->id))->toBeTrue();

    matchRoomRefuses($spectator, 'match', $matchId);
    matchRoomRefuses(User::factory()->create(), 'match', $matchId);
});

it('answers RoomAccess::readableSubject before any room exists, for both kinds', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    $draft = competitionRoomMatch(CompetitionStatus::Draft);
    $desk = competitionRoomGrant(User::factory()->create(), $brand->getKey(), 'competition.record-results');
    $spectator = competitionRoomEntrant($scene['competition']);
    $stranger = User::factory()->create();
    $access = app(RoomAccess::class);

    $readable = fn (User $user, RoomSubjectKind $kind, string $subject) => $access->readableSubject($user, $kind, $subject);

    expect($readable($scene['sideA'], RoomSubjectKind::MatchRoom, $scene['match']->id))->toBeInstanceOf(MatchRoomSubject::class)
        ->and($readable($desk, RoomSubjectKind::MatchRoom, $scene['match']->id))->toBeInstanceOf(MatchRoomSubject::class)
        ->and($readable($spectator, RoomSubjectKind::MatchRoom, $scene['match']->id))->toBeNull()
        ->and($readable($stranger, RoomSubjectKind::MatchRoom, $scene['match']->id))->toBeNull()
        ->and($readable($spectator, RoomSubjectKind::Competition, $scene['competition']->id))->toBeInstanceOf(CompetitionRoomSubject::class)
        ->and($readable($desk, RoomSubjectKind::Competition, $scene['competition']->id))->toBeInstanceOf(CompetitionRoomSubject::class)
        ->and($readable($stranger, RoomSubjectKind::Competition, $scene['competition']->id))->toBeNull()
        // A draft has no room, not even for the desk; nor has an invented id.
        ->and($readable($desk, RoomSubjectKind::Competition, $draft['competition']->id))->toBeNull()
        ->and($readable($desk, RoomSubjectKind::MatchRoom, $draft['match']->id))->toBeNull()
        ->and($readable($desk, RoomSubjectKind::MatchRoom, (string) Str::ulid()))->toBeNull()
        // A competition id is not a match id, and the other way round.
        ->and($readable($desk, RoomSubjectKind::MatchRoom, $scene['competition']->id))->toBeNull();

    // Asking creates nothing.
    expect(Room::withoutBrandScope()->count())->toBe(0);
});

dataset('lost access', [
    'back to incomplete' => [fn (array $scene) => $scene['entrantA']->forceFill(['state' => EntrantState::Incomplete])->save()],
    'withdrawn' => [fn (array $scene) => $scene['entrantA']->forceFill(['state' => EntrantState::Withdrawn])->save()],
    'disqualified' => [fn (array $scene) => $scene['entrantA']->forceFill(['state' => EntrantState::Disqualified])->save()],
    'left the roster' => [fn (array $scene) => CompetitionTeamMember::query()->where('user_id', $scene['sideA']->id)->delete()],
]);

it('refuses a side member on the very next request once they lost access', function (Closure $loseAccess): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    $matchId = $scene['match']->id;

    $this->actingAs($scene['sideA'])->getJson(matchRoomUrl('match', $matchId))->assertOk();
    $this->actingAs($scene['sideA'])->getJson(matchRoomUrl('competition', $scene['competition']->id))->assertOk();

    // Both rooms exist now, so the channel is asked too.
    expect(Room::withoutBrandScope()->count())->toBe(2);

    $loseAccess($scene);

    matchRoomRefuses($scene['sideA'], 'match', $matchId);
    matchRoomRefuses($scene['sideA'], 'competition', $scene['competition']->id);

    // The other side keeps its room.
    $this->actingAs($scene['sideB'])->getJson(matchRoomUrl('match', $matchId))->assertOk();
})->with('lost access');

it('refuses a side whose slot the match moved on from, while it keeps the competition room', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    $matchId = $scene['match']->id;
    $replacement = competitionRoomEntrant($scene['competition']);

    $this->actingAs($scene['sideA'])->getJson(matchRoomUrl('match', $matchId))->assertOk();

    // A correction re-routes slot 1 to another entrant.
    $replacementEntrant = CompetitionTeamMember::query()->where('user_id', $replacement->id)->sole()->competition_team_id;
    MatchSlot::query()->where('competition_match_id', $matchId)->where('position', 1)->update([
        'entrant_id' => $scene['competition']->entrants()->where('competition_team_id', $replacementEntrant)->sole()->id,
    ]);

    matchRoomRefuses($scene['sideA'], 'match', $matchId);
    $this->actingAs($replacement)->getJson(matchRoomUrl('match', $matchId))->assertOk()->assertJsonPath('viewerRole', 'side_a');
    $this->actingAs($scene['sideA'])->getJson(matchRoomUrl('competition', $scene['competition']->id))->assertOk();
});

dataset('ended match', [MatchState::Finished, MatchState::Cancelled]);

it('keeps a finished or cancelled match readable and refuses posts as read-only', function (MatchState $state): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    $matchId = $scene['match']->id;

    $scene['match']->forceFill(['state' => $state])->save();

    $this->actingAs($scene['sideA'])->getJson(matchRoomUrl('match', $matchId))
        ->assertOk()
        ->assertJsonPath('canWrite', false)
        ->assertJsonPath('readOnlyReason', 'read_only')
        ->assertJsonPath('notice', 'This chat is read-only.');

    $this->actingAs($scene['sideA'])->postJson(matchRoomUrl('match', $matchId), ['body' => 'Noch da?'])
        ->assertStatus(422)
        ->assertJsonPath('cause', 'read_only');
})->with('ended match');

it('has no room for a match with an empty slot or of a draft competition, not even for the desk', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $desk = competitionRoomGrant(User::factory()->create(), $brand->getKey(), 'competition.record-results');

    $scene = competitionRoomMatch();
    MatchSlot::query()->where('competition_match_id', $scene['match']->id)->where('position', 2)->update(['entrant_id' => null]);
    matchRoomRefuses($desk, 'match', $scene['match']->id);

    $draft = competitionRoomMatch(CompetitionStatus::Draft);
    matchRoomRefuses($desk, 'match', $draft['match']->id);
    matchRoomRefuses($desk, 'competition', $draft['competition']->id);

    expect(Room::withoutBrandScope()->count())->toBe(0);
});

it('lets the competition\'s entrants into its room, nobody else, and makes it read-only once it finished', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    $competitionId = $scene['competition']->id;
    $spectator = competitionRoomEntrant($scene['competition']);

    $this->actingAs($spectator)->getJson(matchRoomUrl('competition', $competitionId))
        ->assertOk()
        ->assertJsonPath('canWrite', true)
        ->assertJsonPath('kind', 'competition')
        ->assertJsonPath('viewerRole', null);

    $room = Room::withoutBrandScope()->where('subject_type', 'competition')->sole();
    expect($room->event_id)->toBe($scene['competition']->event_id);

    matchRoomRefuses(User::factory()->create(), 'competition', $competitionId);

    $scene['competition']->forceFill(['status' => CompetitionStatus::Finished])->save();

    $this->actingAs($spectator)->getJson(matchRoomUrl('competition', $competitionId))
        ->assertOk()
        ->assertJsonPath('readOnlyReason', 'read_only');
});

dataset('ended competition', [CompetitionStatus::Finished, CompetitionStatus::Cancelled]);

it('refuses posts to the competition room as read-only once the competition finished or was cancelled', function (CompetitionStatus $status): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    $competitionId = $scene['competition']->id;

    $this->actingAs($scene['sideA'])->postJson(matchRoomUrl('competition', $competitionId), ['body' => 'GG'])->assertCreated();

    $scene['competition']->forceFill(['status' => $status])->save();

    $this->actingAs($scene['sideA'])->getJson(matchRoomUrl('competition', $competitionId))
        ->assertOk()
        ->assertJsonPath('canWrite', false)
        ->assertJsonPath('readOnlyReason', 'read_only');
    $this->actingAs($scene['sideA'])->postJson(matchRoomUrl('competition', $competitionId), ['body' => 'Noch da?'])
        ->assertStatus(422)
        ->assertJsonPath('cause', 'read_only');
})->with('ended competition');

it('refuses a match of another brand, even to the desk of this one', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $desk = competitionRoomGrant(User::factory()->create(), $brand->getKey(), 'competition.record-results');

    $other = Brand::factory()->create();
    $this->withBrand($other);
    $this->activateModule('community', $other);
    $this->activateModule('competition', $other);
    $foreign = competitionRoomMatch();
    $this->withBrand($brand);

    matchRoomRefuses($desk, 'match', $foreign['match']->id);
    matchRoomRefuses($desk, 'competition', $foreign['competition']->id);

    expect(Room::withoutBrandScope()->count())->toBe(0);
});

it('refuses another brand\'s match and competition to a community moderator of this brand', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $moderator = competitionRoomGrant(User::factory()->create(), $brand->getKey(), CommunityPermission::ModerateCommunity->value);

    $other = Brand::factory()->create();
    $this->withBrand($other);
    $this->activateModule('community', $other);
    $this->activateModule('competition', $other);
    $foreign = competitionRoomMatch();
    $this->withBrand($brand);

    matchRoomRefuses($moderator, 'match', $foreign['match']->id);
    matchRoomRefuses($moderator, 'competition', $foreign['competition']->id);

    expect(Room::withoutBrandScope()->count())->toBe(0);
});

it('answers nobody for a match that has no room, even when asked directly', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $desk = competitionRoomGrant(User::factory()->create(), $brand->getKey(), 'competition.record-results');
    $this->actingAs($desk);
    $subject = new MatchRoomSubject;

    $emptySlot = competitionRoomMatch();
    MatchSlot::query()->where('competition_match_id', $emptySlot['match']->id)->where('position', 2)->update(['entrant_id' => null]);
    $draft = competitionRoomMatch(CompetitionStatus::Draft);

    foreach ([$emptySlot['match']->id, $draft['match']->id] as $matchId) {
        expect($subject->canRead($desk, $matchId))->toBeFalse()
            ->and($subject->canWrite($desk, $matchId))->toBeFalse()
            ->and($subject->canModerate($desk, $matchId))->toBeFalse()
            ->and($subject->roleOf($desk, $matchId))->toBeNull();
    }

    expect($subject->canModerate($desk, $draft['competition']->id))->toBeFalse()
        ->and((new CompetitionRoomSubject)->canModerate($desk, $draft['competition']->id))->toBeFalse()
        ->and((new CompetitionRoomSubject)->roleOf($desk, $draft['competition']->id))->toBeNull();
});

it('asks the database once per subject and person within one request', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    $matchId = $scene['match']->id;
    $competitionId = $scene['competition']->id;
    $this->actingAs($scene['sideA']);
    $match = new MatchRoomSubject;
    $competition = new CompetitionRoomSubject;

    $ask = function () use ($match, $competition, $scene, $matchId, $competitionId): void {
        foreach (['sideA', 'sideB'] as $side) {
            $match->canRead($scene[$side], $matchId);
            $match->canWrite($scene[$side], $matchId);
            $match->canModerate($scene[$side], $matchId);
            $match->roleOf($scene[$side], $matchId);
            $competition->canRead($scene[$side], $competitionId);
            $competition->canWrite($scene[$side], $competitionId);
            $competition->roleOf($scene[$side], $competitionId);
        }
    };

    $count = function (Closure $run): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        $run();

        return $queries;
    };

    $first = $count($ask);
    $again = $count($ask);

    // The first round reads each subject once and each person's side once
    // (9 queries; 40 before the memo);
    // asking again inside the same request reads nothing. `exists()` is not
    // in the round: it is never remembered.
    expect($first)->toBeLessThanOrEqual(9)
        ->and($again)->toBe(0);
});

it('answers readableSubject with nothing for another brand\'s subject, a community moderator included, for a direct caller', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $moderator = competitionRoomGrant(User::factory()->create(), $brand->getKey(), CommunityPermission::ModerateCommunity->value);

    $other = Brand::factory()->create();
    $this->withBrand($other);
    $this->activateModule('community', $other);
    $this->activateModule('competition', $other);
    $foreign = competitionRoomMatch();
    $this->withBrand($brand);
    $own = competitionRoomMatch();
    $access = app(RoomAccess::class);

    expect($access->readableSubject($moderator, RoomSubjectKind::MatchRoom, $foreign['match']->id))->toBeNull()
        ->and($access->readableSubject($moderator, RoomSubjectKind::Competition, $foreign['competition']->id))->toBeNull()
        // The moderator's own brand still answers.
        ->and($access->readableSubject($moderator, RoomSubjectKind::MatchRoom, $own['match']->id))->toBeInstanceOf(MatchRoomSubject::class)
        ->and($access->readableSubject($moderator, RoomSubjectKind::Competition, $own['competition']->id))->toBeInstanceOf(CompetitionRoomSubject::class);

    expect(Room::withoutBrandScope()->count())->toBe(0);
});

it('does not remember that a room does not exist yet: a slot filled earlier in the request makes it exist', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    $matchId = $scene['match']->id;
    $this->actingAs($scene['sideA']);
    $match = new MatchRoomSubject;

    MatchSlot::query()->where('competition_match_id', $matchId)->where('position', 2)->update(['entrant_id' => null]);

    expect($match->exists($matchId))->toBeFalse();

    MatchSlot::query()->where('competition_match_id', $matchId)->where('position', 2)->update(['entrant_id' => $scene['entrantB']->id]);

    expect($match->exists($matchId))->toBeTrue();
});

it('refuses every kind while community is off for the brand', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();

    // The routes carry `ensure-module:community`: the answer is the gate's 404.
    $this->actingAs($scene['sideA'])->getJson(matchRoomUrl('match', $scene['match']->id))->assertNotFound();
});

it('serves the event room on the generic routes too: an admitted member writes, a moderator only reads', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $eventId = (string) Str::ulid();
    $member = shoutboxActivationAdmitted($brand->getKey(), $eventId);
    $moderator = competitionRoomGrant(User::factory()->create(), $brand->getKey(), CommunityPermission::ModerateCommunity->value);

    $this->actingAs($member)->getJson(matchRoomUrl('event', $eventId))
        ->assertOk()
        ->assertJsonPath('kind', 'event')
        ->assertJsonPath('canWrite', true);
    $this->actingAs($member)->postJson(matchRoomUrl('event', $eventId), ['body' => 'Moin'])->assertCreated();

    // Readable but not writable is the read-only refusal, not a 404.
    $this->actingAs($moderator)->getJson(matchRoomUrl('event', $eventId))
        ->assertOk()
        ->assertJsonPath('canWrite', false)
        ->assertJsonPath('canModerate', true)
        ->assertJsonPath('readOnlyReason', 'read_only');
    $this->actingAs($moderator)->postJson(matchRoomUrl('event', $eventId), ['body' => 'Hallo'])
        ->assertStatus(422)
        ->assertJsonPath('cause', 'read_only');

    matchRoomRefuses(User::factory()->create(), 'event', $eventId);
});

it('ties an event room to the event named on the route: admission to one event opens no other event\'s room', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $eventX = (string) Str::ulid();
    $eventY = (string) Str::ulid();
    $memberX = shoutboxActivationAdmitted($brand->getKey(), $eventX);
    $memberY = shoutboxActivationAdmitted($brand->getKey(), $eventY);

    // Y's room exists, so the channel is asked too.
    $this->actingAs($memberY)->getJson(matchRoomUrl('event', $eventY))->assertOk();
    $this->actingAs($memberX)->getJson(matchRoomUrl('event', $eventX))->assertOk()->assertJsonPath('canWrite', true);

    matchRoomRefuses($memberX, 'event', $eventY);
    $this->actingAs($memberX)->postJson(matchRoomUrl('event', $eventY, 'read'), ['message' => (string) Str::ulid()])->assertNotFound();

    expect(Room::withoutBrandScope()->where('subject_type', 'event')->where('subject_id', $eventY)->sole()->messages()->count())->toBe(0);
});

it('lets anybody leave without creating a room, and knows no other kind', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();

    $this->actingAs(User::factory()->create())->deleteJson(matchRoomUrl('match', $scene['match']->id, 'presence'))->assertNoContent();
    expect(Room::withoutBrandScope()->count())->toBe(0);

    $this->actingAs($scene['sideA'])->getJson(matchRoomUrl('team', $scene['match']->id))->assertNotFound();
    $this->actingAs($scene['sideA'])->getJson(matchRoomUrl('match', 'not-a-ulid'))->assertNotFound();
});

it('describes both kinds without a resolved brand, always naming the event, and answers no reader there', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    $competition = $scene['competition'];
    $match = $scene['match'];
    $names = (new MatchRoomSubject)->sideNames($match);

    // A listener, the sweep, the GDPR export: no brand, no console scope.
    app(BrandContext::class)->forget();

    $competitionRoom = (new CompetitionRoomSubject)->describe($competition->id);
    $matchRoom = (new MatchRoomSubject)->describe($match->id);

    expect($competitionRoom->brandId)->toBe($brand->getKey())
        ->and($competitionRoom->eventId)->toBe($competition->event_id)
        ->and($competitionRoom->title)->toBe($competition->name)
        ->and($competitionRoom->retentionDays)->toBe(30)
        ->and($matchRoom->brandId)->toBe($brand->getKey())
        ->and($matchRoom->eventId)->toBe($competition->event_id)
        ->and($matchRoom->title)->toBe("Round {$match->round} · {$names[1]} vs {$names[2]}")
        ->and($matchRoom->retentionDays)->toBe(90)
        ->and($names)->toHaveKeys([1, 2])
        ->and((new CompetitionRoomSubject)->exists($competition->id))->toBeTrue()
        ->and((new MatchRoomSubject)->exists($match->id))->toBeTrue()
        // Nobody is answered for a brand this process may not reach.
        ->and((new MatchRoomSubject)->canRead($scene['sideA'], $match->id))->toBeFalse()
        ->and((new CompetitionRoomSubject)->canRead($scene['sideA'], $competition->id))->toBeFalse();
});

it('names a subject\'s brand with one cheap read, and null for a subject that does not exist (#428)', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    $match = new MatchRoomSubject;
    $competition = new CompetitionRoomSubject;

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    expect($match->brandOf($scene['match']->id))->toBe($brand->getKey())
        ->and($competition->brandOf($scene['competition']->id))->toBe($brand->getKey())
        ->and($match->brandOf((string) Str::ulid()))->toBeNull()
        ->and($competition->brandOf((string) Str::ulid()))->toBeNull()
        ->and($queries)->toBe(4);
});

it('answers the role of several people in two reads and agrees with roleOf() (#429)', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    $desk = competitionRoomGrant(User::factory()->create(), $brand->getKey(), 'competition.record-results');
    $stranger = User::factory()->create();
    $this->actingAs($desk);
    $match = new MatchRoomSubject;
    $competition = new CompetitionRoomSubject;
    $people = [$scene['sideA'], $scene['sideB'], $desk, $stranger];

    $expected = [];
    foreach ($people as $person) {
        $role = $match->roleOf($person, $scene['match']->id);

        if ($role !== null) {
            $expected[(string) $person->getKey()] = $role;
        }
    }

    expect($match->rolesOf($people, $scene['match']->id))->toBe($expected)
        ->and($expected)->toHaveCount(3)
        ->and($match->rolesOf([], $scene['match']->id))->toBe([])
        ->and($competition->rolesOf($people, $scene['competition']->id))->toBe([(string) $desk->getKey() => 'staff'])
        ->and($match->rolesOf($people, (string) Str::ulid()))->toBe([]);
});
