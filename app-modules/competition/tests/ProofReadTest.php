<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Competition\Data\LeaderboardSettings;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\ProofPolicy;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Models\Stage;
use Konventix\Identity\Models\User;
use Konventix\Platform\Caching\RequestMemo;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Operator;

/**
 * #322: who may open a proof. Competition answers from its own tables; every
 * refusal is a 404 (a 403 on a ULID answers whether it names something), and
 * every answer is private to the browser. Helper names prefixed: Pest
 * helpers are process-global (`.ai/rules/tests.md`).
 */
function proofReadUrl(Competition $competition, string $media): string
{
    return '/tournaments/'.$competition->id.'/proofs/'.$media;
}

function proofReadDeskUrl(Competition $competition, string $media): string
{
    return 'http://admin.tournaments.test/admin/competitions/'.$competition->id.'/proofs/'.$media;
}

it('shows a proof to the roster of either side, privately and under a neutral name', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Storage::fake('media');

    [$competition, , $sides, $proof] = competitionMatchWithProof((string) $brand->getKey());

    foreach ([1, 2] as $position) {
        $reader = competitionProofMember(Entrant::query()->findOrFail($sides[$position]));

        $response = $this->actingAs($reader)->get(proofReadUrl($competition, $proof))->assertOk();

        expect($response->streamedContent())->toBe(competitionProofBytes())
            ->and($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
            ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
            ->and($response->headers->get('Content-Type'))->toBe('image/png')
            ->and($response->headers->get('Content-Disposition'))->toContain('inline')->toContain('image.png');
    }
});

it('answers 404 to a stranger and to a team on the other bracket match, and sends a guest to sign in', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Storage::fake('media');

    [$competition, , $sides, $proof] = competitionMatchWithProof((string) $brand->getKey());

    // Four entrants: the two that do not play the reported match.
    $elsewhere = Entrant::query()->where('competition_id', $competition->id)->whereNotIn('id', array_values($sides))->firstOrFail();

    foreach ([User::factory()->create(), competitionProofMember($elsewhere)] as $viewer) {
        $this->actingAs($viewer)->get(proofReadUrl($competition, $proof))->assertNotFound();
    }

    // `auth` answers before any lookup, so nothing about the ULID leaks.
    auth()->logout();
    $this->get(proofReadUrl($competition, $proof))->assertRedirect();
});

it('stops answering a side once it no longer holds a slot of the match', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Storage::fake('media');

    [$competition, $match, $sides, $proof] = competitionMatchWithProof((string) $brand->getKey());
    $reader = competitionProofMember(Entrant::query()->findOrFail($sides[2]));

    $this->actingAs($reader)->get(proofReadUrl($competition, $proof))->assertOk();

    // A correction upstream moved the side out of its slot.
    MatchSlot::withoutBrandScope()
        ->where('competition_match_id', $match->getKey())
        ->where('entrant_id', $sides[2])
        ->update(['entrant_id' => null]);

    $this->actingAs($reader)->get(proofReadUrl($competition, $proof))->assertNotFound();
});

it('answers 404 for a proof of another competition, for media nobody attached, for a draft competition and across brands', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Storage::fake('media');

    [$competition, , $sides, $proof] = competitionMatchWithProof((string) $brand->getKey());
    [$other, , , $otherProof] = competitionMatchWithProof((string) $brand->getKey());
    $unattached = competitionStoredProof((string) $brand->getKey());

    $foreign = Brand::factory()->create();
    $this->withBrand($foreign);
    $this->activateModule('competition', $foreign);
    [$foreignCompetition, , , $foreignProof] = competitionMatchWithProof((string) $foreign->getKey());
    $this->withBrand($brand);

    $reader = competitionProofMember(Entrant::query()->findOrFail($sides[1]));

    // The reader is on a side of the first competition only.
    $this->actingAs($reader)->get(proofReadUrl($competition, $otherProof))->assertNotFound();
    $this->actingAs($reader)->get(proofReadUrl($other, $proof))->assertNotFound();
    $this->actingAs($reader)->get(proofReadUrl($competition, $unattached))->assertNotFound();
    // Another brand's competition does not exist here, nor does its media.
    $this->actingAs($reader)->get(proofReadUrl($foreignCompetition, $foreignProof))->assertNotFound();
    $this->actingAs($reader)->get(proofReadUrl($competition, $foreignProof))->assertNotFound();

    $this->actingAs($reader)->get(proofReadUrl($competition, $proof))->assertOk();

    $competition->forceFill(['status' => CompetitionStatus::Draft])->save();
    $this->actingAs($reader)->get(proofReadUrl($competition, $proof))->assertNotFound();
});

it('shows a leaderboard proof to the roster of the entrant that filed it and to nobody else', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Storage::fake('media');

    $competition = Competition::factory()
        ->forEvent(competitionPublicEvent((string) $brand->getKey()))
        ->create(['proof_policy' => ProofPolicy::Optional]);
    $stage = Stage::factory()->leaderboard(new LeaderboardSettings)->create(['competition_id' => $competition->getKey()]);
    $mine = Entrant::factory()->create(['competition_id' => $competition->getKey()]);
    $theirs = Entrant::factory()->create(['competition_id' => $competition->getKey()]);
    $reader = competitionProofMember($mine);
    $rival = competitionProofMember($theirs);
    $proof = competitionStoredProof((string) $brand->getKey(), (string) $reader->getKey());

    (new ScoreEntry([
        'stage_id' => $stage->getKey(),
        'entrant_id' => $mine->getKey(),
        'value' => 41.9,
        'proof_media_id' => $proof,
        'submitted_by_user_id' => (string) $reader->getKey(),
    ]))->save();

    $this->actingAs($reader)->get(proofReadUrl($competition, $proof))->assertOk();
    $this->actingAs($rival)->get(proofReadUrl($competition, $proof))->assertNotFound();
});

it('counts a proof read against its own budget of sixty a minute, not the participant write budget', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Storage::fake('media');

    [$competition, , $sides, $proof] = competitionMatchWithProof((string) $brand->getKey());
    $reader = competitionProofMember(Entrant::query()->findOrFail($sides[1]));

    // Past the ten a minute of the participant writes.
    foreach (range(1, 60) as $ignored) {
        $this->actingAs($reader)->get(proofReadUrl($competition, $proof))->assertOk();
    }

    $this->actingAs($reader)->get(proofReadUrl($competition, $proof))->assertTooManyRequests();
});

it('opens a proof for the desk with either results capability and refuses everybody else', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Storage::fake('media');

    [$competition, , , $proof] = competitionMatchWithProof((string) $brand->getKey());
    [$other, , , $otherProof] = competitionMatchWithProof((string) $brand->getKey());

    foreach (['competition.record-results', 'competition.correct-results'] as $permission) {
        [, $admin] = competitionOperator(['platform.access-admin', 'competition.view-competitions', $permission]);

        $response = $this->actingAs($admin)->get(proofReadDeskUrl($competition, $proof))->assertOk();

        expect($response->streamedContent())->toBe(competitionProofBytes())
            ->and($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
    }

    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);

    // Neither results capability: 403 before any lookup.
    $this->actingAs($viewer)->get(proofReadDeskUrl($competition, $proof))->assertForbidden();

    [, $desk] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.record-results']);

    // A proof of another competition is not this competition's to show.
    $this->actingAs($desk)->get(proofReadDeskUrl($competition, $otherProof))->assertNotFound();
    $this->actingAs($desk)->get(proofReadDeskUrl($other, $proof))->assertNotFound();
});

it('answers 404 on both routes for a proof whose stored type is not an image', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Storage::fake('media');

    [$competition, , $sides, $proof] = competitionMatchWithProof((string) $brand->getKey());
    $reader = competitionProofMember(Entrant::query()->findOrFail($sides[1]));
    [, $desk] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.record-results']);

    $this->actingAs($reader)->get(proofReadUrl($competition, $proof))->assertOk();
    $this->actingAs($desk)->get(proofReadDeskUrl($competition, $proof))->assertOk();

    MediaItem::withoutBrandScope()->whereKey($proof)->update(['mime_type' => 'text/html']);

    app(RequestMemo::class)->forgetPrefix('media-item:');

    $this->actingAs($reader)->get(proofReadUrl($competition, $proof))->assertNotFound();
    $this->actingAs($desk)->get(proofReadDeskUrl($competition, $proof))->assertNotFound();
});

it('opens a leaderboard score-entry proof for a record-results desk account', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Storage::fake('media');

    $competition = Competition::factory()
        ->forEvent(competitionPublicEvent((string) $brand->getKey()))
        ->create(['proof_policy' => ProofPolicy::Optional]);
    $stage = Stage::factory()->leaderboard(new LeaderboardSettings)->create(['competition_id' => $competition->getKey()]);
    $entrant = Entrant::factory()->create(['competition_id' => $competition->getKey()]);
    $proof = competitionStoredProof((string) $brand->getKey(), (string) competitionProofMember($entrant)->getKey());

    (new ScoreEntry([
        'stage_id' => $stage->getKey(),
        'entrant_id' => $entrant->getKey(),
        'value' => 41.9,
        'proof_media_id' => $proof,
    ]))->save();

    [, $desk] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.record-results']);

    $response = $this->actingAs($desk)->get(proofReadDeskUrl($competition, $proof))->assertOk();

    expect($response->streamedContent())->toBe(competitionProofBytes());
});

it('answers 404 on the desk route for another operator\'s competition', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Storage::fake('media');

    [$competition, , , $proof] = competitionMatchWithProof((string) $brand->getKey());
    $permissions = ['platform.access-admin', 'competition.view-competitions', 'competition.record-results'];

    // Home first: the helper without an operator takes the first one, which the brand hangs on.
    [, $home] = competitionOperator($permissions);
    [, $stranger] = competitionOperator($permissions, operator: Operator::factory()->create(), host: 'admin.elsewhere.test');

    $this->actingAs($stranger)
        ->get('http://admin.elsewhere.test/admin/competitions/'.$competition->id.'/proofs/'.$proof)
        ->assertNotFound();
    $this->actingAs($home)->get(proofReadDeskUrl($competition, $proof))->assertOk();
});

it('still shows a withdrawn side the proof of its own match', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Storage::fake('media');

    [$competition, , $sides, $proof] = competitionMatchWithProof((string) $brand->getKey());
    $reader = competitionProofMember(Entrant::query()->findOrFail($sides[2]));

    Entrant::query()->whereKey($sides[2])->update(['state' => EntrantState::Withdrawn->value]);

    // The match page keeps showing the match and its history to a withdrawn
    // side, so its roster keeps the claim it was asked to confirm or dispute.
    $this->actingAs($reader)->get(proofReadUrl($competition, $proof))->assertOk();
});
