<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Actions\ReportMatchResult;
use Konventix\Competition\Actions\SubmitScoreEntry;
use Konventix\Competition\Data\LeaderboardSettings;
use Konventix\Competition\Data\MatchReportData;
use Konventix\Competition\Data\ScoreEntryData;
use Konventix\Competition\Enums\ProofPolicy;
use Konventix\Competition\Enums\ResultSubmissionMode;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Caching\RequestMemo;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\MediaItem;

/**
 * #322: a proof id arrives from the participant, and Competition then lets
 * the two sides read whatever it references. So the gate takes an id only
 * from the user who uploaded it, only while it is a fresh protected upload
 * (not a library or gallery item, not somebody else's proof) and only once.
 * Every refusal is the same message and names nothing about the item.
 *
 * Helper names prefixed: Pest helpers are process-global.
 */
function proofGateMessages(Closure $attempt): array
{
    try {
        $attempt();
    } catch (ValidationException $exception) {
        return $exception->errors()['proofMediaId'] ?? [];
    }

    return [];
}

it('accepts a participant\'s own fresh upload on a report and on a score entry', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    Storage::fake('media');

    [$competition, $field, $members] = competitionFieldWithRosters(2, [
        'result_submission_mode' => ResultSubmissionMode::Participants,
        'proof_policy' => ProofPolicy::Optional,
    ]);
    $match = competitionMatchAt(competitionGeneratedStage($competition), 1, 1);
    $sides = competitionSidesOf($match);
    $user = $members[$sides[1]];

    $proof = competitionStoredProof($brandId, $user);

    app(ReportMatchResult::class)->handle($match, Entrant::query()->findOrFail($sides[1]), new MatchReportData(scores: [1 => 16, 2 => 9], proofMediaId: $proof), $user);

    expect(MatchResultReport::query()->where('competition_match_id', $match->getKey())->sole()->proof_media_id)->toBe($proof);

    // The same side files again with the proof its own report already carries.
    app(ReportMatchResult::class)->handle($match->refresh(), Entrant::query()->findOrFail($sides[1]), new MatchReportData(scores: [1 => 15, 2 => 9], proofMediaId: $proof), $user);

    expect(MatchResultReport::query()->where('competition_match_id', $match->getKey())->sole()->proof_media_id)->toBe($proof);

    // The bracket stage above holds sequence 1.
    $board = Stage::factory()->leaderboard(new LeaderboardSettings)->create(['competition_id' => $competition->getKey(), 'sequence' => 2]);
    $entryProof = competitionStoredProof($brandId, $user);
    $entry = app(SubmitScoreEntry::class)->handle($board, $field[0], new ScoreEntryData(value: 41.9, proofMediaId: $entryProof), $user);

    expect($entry->proof_media_id)->toBe($entryProof);
});

it('refuses somebody else\'s proof, a gallery item, a library item and an already attached proof, all with the one message', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    Storage::fake('media');

    [$competition, , $members] = competitionFieldWithRosters(2, [
        'result_submission_mode' => ResultSubmissionMode::Participants,
        'proof_policy' => ProofPolicy::Optional,
    ]);
    $match = competitionMatchAt(competitionGeneratedStage($competition), 1, 1);
    $sides = competitionSidesOf($match);
    $user = $members[$sides[1]];
    $rival = $members[$sides[2]];

    // The rival's fresh upload, and a proof already on the rival's own report.
    $rivalsProof = competitionStoredProof($brandId, $rival);
    $attached = competitionStoredProof($brandId, $rival);
    app(ReportMatchResult::class)->handle($match, Entrant::query()->findOrFail($sides[2]), new MatchReportData(scores: [1 => 9, 2 => 16], proofMediaId: $attached), $rival);

    // A protected gallery image the user themselves uploaded, claimed by the gallery module.
    $gallery = competitionStoredProof($brandId, $user);
    app(MediaLibrary::class)->recordUsage($gallery, 'gallery', 'image', (string) Str::ulid());

    // A library item the user uploaded: not protected.
    $library = (string) MediaItem::factory()->create(['uploaded_by_user_id' => $user])->getKey();

    // A public item (a gallery's published image) of the same uploader.
    $public = (string) MediaItem::factory()->create(['uploaded_by_user_id' => $user])->getKey();
    MediaItem::withoutBrandScope()->whereKey($public)->update(['access' => MediaAccess::Public->value]);
    app(RequestMemo::class)->forgetPrefix('media-item:');

    // The user's own proof, filed once for the user's own side with a score that differs from the rival's, so the match stays disputed and open for further reports.
    $mine = competitionStoredProof($brandId, $user);
    app(ReportMatchResult::class)->handle($match->refresh(), Entrant::query()->findOrFail($sides[1]), new MatchReportData(scores: [1 => 16, 2 => 9], proofMediaId: $mine), $user);

    $expected = ['This proof image is unknown. Please upload it again.'];

    foreach ([
        'somebody else\'s fresh upload' => $rivalsProof,
        'a gallery item' => $gallery,
        'a library item' => $library,
        'a public item' => $public,
        'a proof another report carries' => $attached,
        'an unknown id' => (string) Str::ulid(),
    ] as $why => $id) {
        $messages = proofGateMessages(fn () => app(ReportMatchResult::class)->handle(
            $match->refresh(),
            Entrant::query()->findOrFail($sides[1]),
            new MatchReportData(scores: [1 => 16, 2 => 9], proofMediaId: $id),
            $user,
        ));

        expect($messages)->toBe($expected, $why);
    }

    // The rival cannot take the user's proof either (also somebody else's upload).
    expect(proofGateMessages(fn () => app(ReportMatchResult::class)->handle(
        $match->refresh(),
        Entrant::query()->findOrFail($sides[2]),
        new MatchReportData(scores: [1 => 9, 2 => 16], proofMediaId: $mine),
        $rival,
    )))->toBe($expected);

    // The refused attempts left the user's report on its own proof.
    expect(MatchResultReport::query()->where('entrant_id', $sides[1])->sole()->proof_media_id)->toBe($mine);
});

it('refuses on a score entry what it refuses on a report', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    Storage::fake('media');

    [$competition, $field] = competitionFieldWithRosters(2, [
        'result_submission_mode' => ResultSubmissionMode::Participants,
        'proof_policy' => ProofPolicy::Optional,
    ]);
    $stage = Stage::factory()->leaderboard(new LeaderboardSettings)->create(['competition_id' => $competition->getKey()]);
    $user = (string) Str::ulid();
    $other = (string) Str::ulid();

    $theirs = competitionStoredProof($brandId, $other);
    $first = competitionStoredProof($brandId, $user);
    app(SubmitScoreEntry::class)->handle($stage, $field[0], new ScoreEntryData(value: 40.0, proofMediaId: $first), $user);

    foreach ([$theirs, $first, (string) MediaItem::factory()->create(['uploaded_by_user_id' => $user])->getKey()] as $id) {
        // `$first` is taken by the first entry of another entrant; the rest are somebody else's or a library item.
        $messages = proofGateMessages(fn () => app(SubmitScoreEntry::class)->handle(
            $stage,
            $field[1],
            new ScoreEntryData(value: 39.0, proofMediaId: $id),
            $user,
        ));

        expect($messages)->toBe(['This proof image is unknown. Please upload it again.']);
    }

    expect(ScoreEntry::query()->where('stage_id', $stage->getKey())->count())->toBe(1);
});

it('refuses a proof a report already carries when the same user sends it on a score entry, for that one reason', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    Storage::fake('media');

    [$competition, $field, $members] = competitionFieldWithRosters(2, [
        'result_submission_mode' => ResultSubmissionMode::Participants,
        'proof_policy' => ProofPolicy::Optional,
    ]);
    $match = competitionMatchAt(competitionGeneratedStage($competition), 1, 1);
    $sides = competitionSidesOf($match);
    $user = $members[$sides[1]];

    // The user's own fresh upload, filed on the user's own report: the report
    // is the only thing left that rules it out on a second row.
    $proof = competitionStoredProof($brandId, $user);
    app(ReportMatchResult::class)->handle($match, Entrant::query()->findOrFail($sides[1]), new MatchReportData(scores: [1 => 16, 2 => 9], proofMediaId: $proof), $user);

    $board = Stage::factory()->leaderboard(new LeaderboardSettings)->create(['competition_id' => $competition->getKey(), 'sequence' => 2]);

    expect(proofGateMessages(fn () => app(SubmitScoreEntry::class)->handle(
        $board,
        $field[0],
        new ScoreEntryData(value: 39.0, proofMediaId: $proof),
        $user,
    )))->toBe(['This proof image is unknown. Please upload it again.'])
        ->and(ScoreEntry::query()->where('stage_id', $board->getKey())->count())->toBe(0);
});

it('lets a score entry that is replaced send its own proof again', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    Storage::fake('media');

    [$competition, $field] = competitionFieldWithRosters(2, [
        'result_submission_mode' => ResultSubmissionMode::Participants,
        'proof_policy' => ProofPolicy::Optional,
    ]);
    $stage = Stage::factory()->leaderboard(new LeaderboardSettings)->create(['competition_id' => $competition->getKey()]);
    $user = (string) Str::ulid();

    $proof = competitionStoredProof($brandId, $user);
    $entry = app(SubmitScoreEntry::class)->handle($stage, $field[0], new ScoreEntryData(value: 40.0, proofMediaId: $proof), $user);
    $again = app(SubmitScoreEntry::class)->handle($stage, $field[0], new ScoreEntryData(value: 41.0, proofMediaId: $proof), $user);

    expect($again->getKey())->toBe($entry->getKey())
        ->and($again->proof_media_id)->toBe($proof);
});

it('takes the advisory lock on the proof id before it reads who owns or references it', function (): void {
    $brand = $this->withBrand();
    Storage::fake('media');

    [$competition, , $members] = competitionFieldWithRosters(2, [
        'result_submission_mode' => ResultSubmissionMode::Participants,
        'proof_policy' => ProofPolicy::Optional,
    ]);
    $match = competitionMatchAt(competitionGeneratedStage($competition), 1, 1);
    $sides = competitionSidesOf($match);
    $user = $members[$sides[1]];
    $proof = competitionStoredProof((string) $brand->getKey(), $user);

    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    app(ReportMatchResult::class)->handle($match, Entrant::query()->findOrFail($sides[1]), new MatchReportData(scores: [1 => 16, 2 => 9], proofMediaId: $proof), $user);

    $lock = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock') && str_contains($sql, 'hashtextextended'));
    $ownership = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'from "media_items"') && str_contains($sql, 'uploaded_by_user_id'));
    $referenced = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'from "match_result_reports"') && str_contains($sql, 'proof_media_id'));

    expect($lock)->not->toBeFalse()
        ->and($ownership)->not->toBeFalse()
        ->and($referenced)->not->toBeFalse()
        ->and($lock)->toBeLessThan($ownership)
        ->and($lock)->toBeLessThan($referenced);
});
