<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\GameOps\Actions\ForgetSessionMember;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Identity\Events\UserAnonymized;

/**
 * Session snapshots hold the roster as user ULIDs (spec §4.3, ADR-0004):
 * erased with the person, listed in the person's export.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    ['game' => $this->game, 'mode' => $this->mode] = gameOpsStage();
    $this->userId = (string) Str::ulid();
    $this->otherId = (string) Str::ulid();
    $this->mine = MatchSession::factory()->create([
        'game_id' => $this->game->id,
        'game_mode_id' => $this->mode->id,
        'scheduled_at' => now()->addHours(2),
        'sides' => [
            ['entrant_id' => (string) Str::ulid(), 'name' => 'Team Alpha', 'member_user_ids' => [$this->userId, $this->otherId]],
            ['entrant_id' => (string) Str::ulid(), 'name' => 'Team Beta', 'member_user_ids' => [(string) Str::ulid()]],
        ],
    ]);
    $this->theirs = MatchSession::factory()->create(['game_id' => $this->game->id, 'game_mode_id' => $this->mode->id]);
});

it('removes an anonymized person from every session roster and nobody else', function (): void {
    $before = $this->theirs->sides;

    // Ungated: the module is not even switched on for the brand.
    event(new UserAnonymized(userId: $this->userId, anonymizedAt: now()->toIso8601String()));

    expect($this->mine->refresh()->sides[0]['member_user_ids'])->toBe([$this->otherId])
        ->and($this->mine->sides[0]['name'])->toBe('Team Alpha')
        ->and($this->mine->memberUserIds())->not->toContain($this->userId)
        ->and($this->theirs->refresh()->sides)->toBe($before);
});

it('lists the sessions a person was on in the GDPR export, and removes them from the rosters on deletion', function (): void {
    $handler = app(GdprHandlerRegistry::class)->get('game-ops');

    $export = $handler->exportFor(SubjectRef::forUser($this->userId));

    expect($export['match_sessions'])->toBe([[
        'competition_match_id' => $this->mine->competition_match_id,
        'scheduled_at' => $this->mine->scheduled_at->toIso8601String(),
        'state' => 'waiting',
    ]])
        ->and($handler->exportFor(SubjectRef::forUser((string) Str::ulid()))['match_sessions'])->toBe([]);

    $handler->delete(SubjectRef::forUser($this->userId), DeletionMode::Erase);

    expect($this->mine->refresh()->memberUserIds())->not->toContain($this->userId)
        ->and($handler->exportFor(SubjectRef::forUser($this->userId))['match_sessions'])->toBe([]);
});

it('reaches every session of a person on more than one chunk of sessions', function (): void {
    $count = ForgetSessionMember::CHUNK * 2 + 5;
    MatchSession::factory()->count($count)->create([
        'game_id' => $this->game->id,
        'game_mode_id' => $this->mode->id,
        'sides' => [['entrant_id' => (string) Str::ulid(), 'name' => 'Team Alpha', 'member_user_ids' => [$this->userId]]],
    ]);

    $changed = gameOpsDispatch(ForgetSessionMember::class, $this->userId);

    expect($changed)->toBe($count + 1)
        ->and(MatchSession::withoutBrandScope()->havingMember($this->userId)->count())->toBe(0)
        ->and(gameOpsDispatch(ForgetSessionMember::class, $this->userId))->toBe(0);
});
