<?php

declare(strict_types=1);

use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Competition\Actions\ReportMatchResult;
use Konventix\Competition\Board\BoardCache;
use Konventix\Competition\Data\LeaderboardSettings;
use Konventix\Competition\Data\MatchReportData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\ResultSubmissionMode;
use Konventix\Competition\Enums\TeamRole;
use Konventix\Competition\Gdpr\CompetitionGdprHandler;
use Konventix\Competition\Gdpr\ForgetPerson;
use Konventix\Competition\Jobs\DeletePersonsProofsJob;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\EligibleRegistration;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchHistoryEntry;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\ParticipantProfile;
use Konventix\Competition\Models\PlayCall;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Models\Stage;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventPublished;
use Konventix\Identity\Events\UserAnonymized;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\MediaItem;

/**
 * Design §13: `CompetitionGdprHandler` exports what a person did here —
 * reports, score entries and history rows, beside the memberships,
 * interests and linked accounts earlier slices already export — and
 * erasure reaches every table added since, the eligibility read model
 * included.
 *
 * Helper names prefixed: Pest helpers are process-global
 * (`.ai/rules/tests.md`).
 */

/**
 * One person who has reported a result for their side, submitted a
 * leaderboard entry and holds a confirmed registration.
 *
 * @return array{subject: string, matchId: string, entrantId: string, stageId: string, eventId: string}
 */
function gdprTestPerson(): array
{
    [$competition, , $members] = competitionFieldWithRosters(2, [
        'result_submission_mode' => ResultSubmissionMode::Participants,
    ]);

    $stage = competitionGeneratedStage($competition);
    $match = competitionMatchAt($stage, 1, 1);
    $sides = competitionSidesOf($match);
    $subject = $members[$sides[1]];

    /** @var Entrant $entrant */
    $entrant = Entrant::query()->findOrFail($sides[1]);

    app(ReportMatchResult::class)->handle($match, $entrant, new MatchReportData(scores: [1 => 16, 2 => 9]), $subject);

    $board = Competition::factory()->create(['result_submission_mode' => ResultSubmissionMode::Participants]);
    $boardStage = Stage::factory()->leaderboard(new LeaderboardSettings)->create(['competition_id' => $board->getKey()]);
    $boardEntrant = Entrant::factory()->create(['competition_id' => $board->getKey()]);

    (new ScoreEntry([
        'stage_id' => $boardStage->getKey(),
        'entrant_id' => $boardEntrant->getKey(),
        'value' => 41.9,
        'note' => 'Bestzeit auf der Wüstenstrecke',
        'submitted_by_user_id' => $subject,
    ]))->save();

    competitionConfirmedRegistrant($competition->event_id, (string) $competition->brand_id, $subject);

    return [
        'subject' => $subject,
        'matchId' => (string) $match->getKey(),
        'entrantId' => $sides[1],
        'stageId' => (string) $boardStage->getKey(),
        'eventId' => (string) $competition->event_id,
    ];
}

it('exports the reports, score entries and history rows a person wrote', function (): void {
    $this->withBrand();

    $person = gdprTestPerson();

    $export = (new CompetitionGdprHandler)->exportFor(SubjectRef::forUser($person['subject']));

    expect($export)->toHaveKeys(['team_memberships', 'interests', 'linked_accounts', 'result_reports', 'score_entries', 'match_history'])
        // One captaincy, from the field builder.
        ->and($export['team_memberships'])->toHaveCount(1)
        ->and($export['result_reports'])->toHaveCount(1)
        ->and($export['result_reports'][0])->toMatchArray([
            'competition_match_id' => $person['matchId'],
            'entrant_id' => $person['entrantId'],
            'scores' => [1 => 16, 2 => 9],
            'proof_media_id' => null,
        ])
        ->and($export['score_entries'])->toHaveCount(1)
        ->and($export['score_entries'][0])->toMatchArray([
            'stage_id' => $person['stageId'],
            'value' => 41.9,
            'note' => 'Bestzeit auf der Wüstenstrecke',
            'submitted' => true,
            'verified' => false,
            'rejected' => false,
            'rejection_note' => null,
        ])
        // The report wrote one history row with the person as its actor
        // (§8.6); nothing else in this story names them.
        ->and(array_column($export['match_history'], 'kind'))->toBe(['reported'])
        ->and($export['match_history'][0]['competition_match_id'])->toBe($person['matchId']);
});

it('gives a verifier the entry they verified but not the submitter\'s note', function (): void {
    // Final review, part 2, M1: the note is the submitter's words. A desk
    // member who verified the entry exports that they did, and no copy of
    // somebody else's free text.
    $this->withBrand();

    $person = gdprTestPerson();
    $verifier = (string) Str::ulid();

    ScoreEntry::query()->where('stage_id', $person['stageId'])->sole()
        ->forceFill(['verified_by_user_id' => $verifier, 'verified_at' => now()])
        ->save();

    $export = (new CompetitionGdprHandler)->exportFor(SubjectRef::forUser($verifier));

    expect($export['score_entries'])->toHaveCount(1)
        ->and($export['score_entries'][0])->toMatchArray([
            'stage_id' => $person['stageId'],
            'note' => null,
            'submitted' => false,
            'verified' => true,
        ]);

    // The submitter still gets their own note.
    expect((new CompetitionGdprHandler)->exportFor(SubjectRef::forUser($person['subject']))['score_entries'][0]['note'])
        ->toBe('Bestzeit auf der Wüstenstrecke');
});

it('exports nothing for somebody who never took part', function (): void {
    $this->withBrand();

    gdprTestPerson();

    $export = (new CompetitionGdprHandler)->exportFor(SubjectRef::forUser((string) Str::ulid()));

    expect($export['result_reports'])->toBe([])
        ->and($export['score_entries'])->toBe([])
        ->and($export['match_history'])->toBe([]);
});

it('forgets the person on every row that stays, eligibility included', function (): void {
    $this->withBrand();

    $person = gdprTestPerson();
    $subject = SubjectRef::forUser($person['subject']);

    expect(EligibleRegistration::query()->where('user_id', $person['subject'])->count())->toBe(1);

    (new CompetitionGdprHandler)->delete($subject, DeletionMode::Erase);

    // The rows are the competition's history and stay; the person does not.
    expect(EligibleRegistration::query()->where('event_id', $person['eventId'])->count())->toBe(1)
        ->and(EligibleRegistration::query()->where('user_id', $person['subject'])->count())->toBe(0)
        ->and(MatchResultReport::query()->where('competition_match_id', $person['matchId'])->sole()->reported_by_user_id)->toBeNull()
        ->and(MatchHistoryEntry::query()->where('competition_match_id', $person['matchId'])->where('actor_user_id', $person['subject'])->exists())->toBeFalse()
        ->and(ScoreEntry::query()->where('stage_id', $person['stageId'])->sole()->submitted_by_user_id)->toBeNull();

    // And a second export finds nothing left to show.
    $export = (new CompetitionGdprHandler)->exportFor($subject);

    expect($export['result_reports'])->toBe([])
        ->and($export['score_entries'])->toBe([])
        ->and($export['match_history'])->toBe([]);
});

it('hands an erased captain\'s team to its longest-standing member, leaves a team of one captainless, and the pages still render', function (): void {
    // Controller ruling on final review part 4, I3 (design §14): erasure keeps
    // the membership row but not the captaincy, which would otherwise sit on
    // a forgotten account and lock the team out of check-in, withdrawal and
    // a new invite code for the rest of the event.
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);

    $eventId = (string) Str::ulid();
    event(new EventCreated(
        eventId: $eventId,
        brandId: (string) $brand->getKey(),
        slug: 'sxlan-27',
        name: 'SXLan 27',
        startsAt: '2026-11-20 10:00:00',
        endsAt: '2026-11-22 18:00:00',
        timezone: 'Europe/Berlin',
        predecessorEventId: null,
    ));
    event(new EventPublished(eventId: $eventId, brandId: (string) $brand->getKey(), publishedAt: '2026-10-01T10:00:00+00:00'));

    [$competition, [$full, $alone], $members] = competitionFieldWithRosters(2, ['event_id' => $eventId, 'slug' => 'main-cup']);
    $stage = competitionGeneratedStage($competition);
    $competition->forceFill(['status' => CompetitionStatus::Running])->save();

    $captain = $members[$full->id];
    $loneCaptain = $members[$alone->id];

    // Three more on the full team, joining a minute apart, each with the
    // profile every account gets at registration. "first" has stood longest
    // after the captain, but asked to be erased earlier.
    $joined = [];

    foreach (['first', 'second', 'third'] as $which) {
        $this->travel(1)->minutes();

        $joined[$which] = (string) Str::ulid();
        competitionParticipantName($joined[$which], ucfirst($which), $which.'-'.Str::lower(Str::random(6)));

        $member = new CompetitionTeamMember([
            'competition_team_id' => $full->competition_team_id,
            'user_id' => $joined[$which],
            'role' => TeamRole::Member,
        ]);
        $member->forceFill(['brand_id' => $full->brand_id])->save();
    }

    $handler = new CompetitionGdprHandler;
    $handler->delete(SubjectRef::forUser($joined['first']), DeletionMode::Erase);
    $handler->delete(SubjectRef::forUser($captain), DeletionMode::Erase);
    $handler->delete(SubjectRef::forUser($loneCaptain), DeletionMode::Erase);

    /** @var CompetitionTeam $fullTeam */
    $fullTeam = CompetitionTeam::query()->findOrFail($full->competition_team_id);
    /** @var CompetitionTeam $loneTeam */
    $loneTeam = CompetitionTeam::query()->findOrFail($alone->competition_team_id);

    // The full team: the captain's row stays, as a member. By standing the
    // order is first, second, third; "first" was erased before, so the
    // captaincy skips that forgotten account (round 2, M-e) and goes to
    // "second". "third" is still a member. All five rows stay.
    expect($fullTeam->captain()?->user_id)->toBe($joined['second'])
        ->and($fullTeam->isCaptain($captain))->toBeFalse()
        ->and($fullTeam->isCaptain($joined['first']))->toBeFalse()
        ->and(CompetitionTeamMember::query()->where('competition_team_id', $fullTeam->id)->where('user_id', $captain)->value('role'))->toBe(TeamRole::Member)
        ->and(CompetitionTeamMember::query()->where('competition_team_id', $fullTeam->id)->count())->toBe(4)
        // The lone captain's team has nobody to hand to: no captain, the desk
        // steps in. The row stays.
        ->and($loneTeam->captain())->toBeNull()
        ->and(CompetitionTeamMember::query()->where('competition_team_id', $loneTeam->id)->count())->toBe(1);

    // And the public pages of the team and its match still render.
    $match = competitionMatchAt($stage, 1, 1);

    $this->get('/events/sxlan-27/tournaments/main-cup/teams/'.$full->competition_team_id)->assertOk();
    $this->app->forgetScopedInstances();
    $this->get('/events/sxlan-27/tournaments/main-cup/matches/'.$match->id)->assertOk();
});

it('exports and erases the calls to play a person issued, and forgets the boards that name them', function (): void {
    $this->withBrand();
    [$competition, , $members] = competitionFieldWithRosters(4, ['status' => CompetitionStatus::Running]);
    $stage = competitionGeneratedStage($competition);
    $issuer = (string) Str::ulid();
    $member = array_values($members)[0];

    $call = new PlayCall(['stage_id' => $stage->id, 'bracket' => null, 'round' => 1, 'issued_by' => $issuer, 'issued_at' => now()]);
    $call->forceFill(['brand_id' => $stage->brand_id])->save();
    Cache::put(BoardCache::key($competition->event_id, 30), 'names inside', 300);

    $export = (new CompetitionGdprHandler)->exportFor(SubjectRef::forUser($issuer));
    expect($export['play_calls'])->toHaveCount(1)
        ->and($export['play_calls'][0]['round'])->toBe(1);

    (new CompetitionGdprHandler)->delete(SubjectRef::forUser($issuer), DeletionMode::Erase);
    expect($call->refresh()->issued_by)->toBeNull();

    (new CompetitionGdprHandler)->delete(SubjectRef::forUser($member), DeletionMode::Erase);
    expect(Cache::has(BoardCache::key($competition->event_id, 30)))->toBeFalse();
});

it('forgets the cached boards only after the person\'s tombstone is written, so a rebuild cannot cache the old name (#375)', function (): void {
    $this->withBrand();
    [$competition, , $members] = competitionFieldWithRosters(4, ['status' => CompetitionStatus::Running]);
    competitionGeneratedStage($competition);
    $member = array_values($members)[0];
    // The store only reports `KeyForgotten` for a key that was there, so every box is cached.
    foreach (BoardCache::BOXES as $box) {
        Cache::put(BoardCache::key($competition->event_id, $box), 'names inside', 300);
    }

    $tombstonedWhenForgotten = [];

    Event::listen(KeyForgotten::class, function (KeyForgotten $forgotten) use (&$tombstonedWhenForgotten, $member): void {
        if (str_starts_with($forgotten->key, 'competition:board:')) {
            $tombstonedWhenForgotten[] = ParticipantProfile::query()->where('user_id', $member)->whereNotNull('anonymized_at')->exists();
        }
    });

    ForgetPerson::forever($member, now());

    // One forget per box size, each after the tombstone.
    expect($tombstonedWhenForgotten)->toBe([true, true, true])
        ->and(Cache::has(BoardCache::key($competition->event_id, 30)))->toBeFalse();
});

it('deletes the proof object of an erased uploader, nulls every reference to it and keeps the scores', function (): void {
    $brand = $this->withBrand();
    Storage::fake('media');

    [$competition, $match, $sides, $proof, $members] = competitionMatchWithProof((string) $brand->getKey());
    $subject = $members[$sides[1]];
    $stage = Stage::factory()->leaderboard(new LeaderboardSettings)->create(['competition_id' => $competition->getKey(), 'sequence' => 2]);
    $entryProof = competitionStoredProof((string) $brand->getKey(), $subject);
    $entry = new ScoreEntry([
        'stage_id' => $stage->getKey(),
        'entrant_id' => $sides[1],
        'value' => 41.9,
        'proof_media_id' => $entryProof,
        'submitted_by_user_id' => $subject,
    ]);
    $entry->save();

    // A bystander's proof, filed by somebody else on the other side.
    $otherProof = competitionStoredProof((string) $brand->getKey(), $members[$sides[2]]);
    app(ReportMatchResult::class)->handle(
        $match->refresh(),
        Entrant::query()->findOrFail($sides[2]),
        new MatchReportData(scores: [1 => 16, 2 => 9], proofMediaId: $otherProof),
        $members[$sides[2]],
    );

    $path = MediaItem::withoutBrandScope()->findOrFail($proof)->path;

    expect(Storage::disk('media')->exists($path))->toBeTrue()
        ->and(MatchHistoryEntry::withoutBrandScope()->where('payload->proofMediaId', $proof)->count())->toBe(1);

    (new CompetitionGdprHandler)->delete(SubjectRef::forUser($subject), DeletionMode::Erase);

    // The objects and their rows are gone; the references are nulled.
    expect(MediaItem::withoutBrandScope()->whereKey($proof)->exists())->toBeFalse()
        ->and(MediaItem::withoutBrandScope()->whereKey($entryProof)->exists())->toBeFalse()
        ->and(Storage::disk('media')->exists($path))->toBeFalse()
        ->and(MatchResultReport::query()->where('entrant_id', $sides[1])->sole()->proof_media_id)->toBeNull()
        ->and($entry->refresh()->proof_media_id)->toBeNull()
        ->and(MatchHistoryEntry::withoutBrandScope()->where('payload->proofMediaId', $proof)->exists())->toBeFalse();

    // The results stay: the report's scores and the entry's value.
    expect(MatchResultReport::query()->where('entrant_id', $sides[1])->sole()->normalisedScores())->toBe([1 => 16, 2 => 9])
        ->and((float) $entry->value)->toBe(41.9)
        ->and(MatchHistoryEntry::withoutBrandScope()->where('competition_match_id', $match->getKey())->where('kind', 'reported')->count())->toBe(2);

    // Somebody else's proof is untouched.
    expect(MediaItem::withoutBrandScope()->whereKey($otherProof)->exists())->toBeTrue()
        ->and(MatchResultReport::query()->where('entrant_id', $sides[2])->sole()->proof_media_id)->toBe($otherProof);

    // Idempotent: a second run finds nothing to do and does not fail.
    (new CompetitionGdprHandler)->delete(SubjectRef::forUser($subject), DeletionMode::Erase);
});

it('also deletes the erased person\'s never-attached proof uploads, and nobody else\'s, nor a gallery image of theirs (R-PF6)', function (): void {
    $brand = $this->withBrand();
    Storage::fake('media');
    $brandId = (string) $brand->getKey();

    [, $match, $sides, $attached, $members] = competitionMatchWithProof($brandId);
    $subject = $members[$sides[1]];

    $unattached = competitionStoredProof($brandId, $subject);
    $othersUpload = competitionStoredProof($brandId, $members[$sides[2]]);
    $galleryImage = competitionStoredProof($brandId, $subject);
    app(MediaLibrary::class)->recordUsage($galleryImage, 'gallery', 'image', (string) Str::ulid());
    // Uploaded by the subject but carried by another person's report: not theirs to erase.
    $carriedByOther = competitionStoredProof($brandId, $members[$sides[2]]);
    app(ReportMatchResult::class)->handle(
        $match->refresh(),
        Entrant::query()->findOrFail($sides[2]),
        new MatchReportData(scores: [1 => 16, 2 => 9], proofMediaId: $carriedByOther),
        $members[$sides[2]],
    );
    MediaItem::withoutBrandScope()->whereKey($carriedByOther)->update(['uploaded_by_user_id' => $subject]);

    $paths = MediaItem::withoutBrandScope()->whereKey([$attached, $unattached, $othersUpload, $galleryImage, $carriedByOther])->pluck('path', 'id');

    (new CompetitionGdprHandler)->delete(SubjectRef::forUser($subject), DeletionMode::Erase);

    expect(MediaItem::withoutBrandScope()->whereKey($attached)->exists())->toBeFalse()
        ->and(MediaItem::withoutBrandScope()->whereKey($unattached)->exists())->toBeFalse()
        ->and(Storage::disk('media')->exists($paths[$unattached]))->toBeFalse()
        ->and(MediaItem::withoutBrandScope()->whereKey($othersUpload)->exists())->toBeTrue()
        ->and(MediaItem::withoutBrandScope()->whereKey($galleryImage)->exists())->toBeTrue()
        ->and(Storage::disk('media')->exists($paths[$galleryImage]))->toBeTrue()
        ->and(MediaItem::withoutBrandScope()->whereKey($carriedByOther)->exists())->toBeTrue();
});

it('queues the proof deletion when the erasure arrives as Identity\'s UserAnonymized, and the job deletes the same proofs and keeps the scores', function (): void {
    $brand = $this->withBrand();
    Storage::fake('media');
    $brandId = (string) $brand->getKey();

    [$competition, $match, $sides, $attached, $members] = competitionMatchWithProof($brandId);
    $subject = $members[$sides[1]];
    $stage = Stage::factory()->leaderboard(new LeaderboardSettings)->create(['competition_id' => $competition->getKey(), 'sequence' => 2]);
    $entryProof = competitionStoredProof($brandId, $subject);
    $entry = new ScoreEntry([
        'stage_id' => $stage->getKey(),
        'entrant_id' => $sides[1],
        'value' => 41.9,
        'proof_media_id' => $entryProof,
        'submitted_by_user_id' => $subject,
    ]);
    $entry->save();
    $unattached = competitionStoredProof($brandId, $subject);
    $othersUpload = competitionStoredProof($brandId, $members[$sides[2]]);
    $path = MediaItem::withoutBrandScope()->findOrFail($attached)->path;

    Bus::fake([DeletePersonsProofsJob::class]);

    event(new UserAnonymized(userId: $subject, anonymizedAt: now()->toIso8601String()));

    // Pushed, not run inline: nothing is deleted on the fan-out's own path.
    Bus::assertDispatched(DeletePersonsProofsJob::class, fn (DeletePersonsProofsJob $job): bool => $job->userId === $subject);
    expect(MediaItem::withoutBrandScope()->whereKey($attached)->exists())->toBeTrue();

    (new DeletePersonsProofsJob($subject))->handle();

    expect(MediaItem::withoutBrandScope()->whereKey([$attached, $entryProof, $unattached])->exists())->toBeFalse()
        ->and(Storage::disk('media')->exists($path))->toBeFalse()
        ->and(MatchResultReport::query()->where('entrant_id', $sides[1])->sole()->proof_media_id)->toBeNull()
        ->and($entry->refresh()->proof_media_id)->toBeNull()
        ->and(MatchHistoryEntry::withoutBrandScope()->where('payload->proofMediaId', $attached)->exists())->toBeFalse()
        // The results stay.
        ->and(MatchResultReport::query()->where('entrant_id', $sides[1])->sole()->normalisedScores())->toBe([1 => 16, 2 => 9])
        ->and((float) $entry->value)->toBe(41.9)
        // Somebody else's upload is untouched.
        ->and(MediaItem::withoutBrandScope()->whereKey($othersUpload)->exists())->toBeTrue();

    // The handler running after the job (the same fan-out) finds nothing and does not fail.
    (new CompetitionGdprHandler)->delete(SubjectRef::forUser($subject), DeletionMode::Erase);
});
