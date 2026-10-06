<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Konventix\Competition\Enums\ProofPolicy;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\MediaItem;

/**
 * #322: a proof is protected media (ADR-0077). The library never serves it,
 * never links it and never offers it in a picker; Competition's own routes
 * are the only readers (ProofReadTest).
 */
it('stores an uploaded proof as protected media the library never serves, whatever the file was called', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Storage::fake('media');

    [$competition, $field] = competitionFieldWithRosters(1, [
        'proof_policy' => ProofPolicy::Optional,
        'event_id' => competitionPublicEvent((string) $brand->getKey()),
    ]);
    $player = competitionProofMember($field[0]);

    $response = $this->actingAs($player)
        ->withHeader('Accept', 'application/json')
        ->post('/tournaments/'.$competition->id.'/proofs', [
            'entrant_id' => (string) $field[0]->getKey(),
            // A GIF named after a person: neither the extension of the
            // client's name nor the name itself may reach the stored row.
            'file' => UploadedFile::fake()->image('Erika_Mustermann_scoreboard.gif', 64, 64),
        ])
        ->assertCreated();

    $mediaId = (string) $response->json('proofMediaId');
    $item = MediaItem::withoutBrandScope()->findOrFail($mediaId);

    expect($item->access)->toBe(MediaAccess::Protected)
        ->and($item->brand_id)->toBe($competition->brand_id)
        ->and($item->path)->toMatch('#^'.$brand->getKey().'/protected/[a-z0-9]{40}/[a-z0-9]{26}\.gif$#')
        ->and($item->mime_type)->toBe('image/gif')
        ->and($item->original_filename)->toBe('image.gif')
        ->and($item->uploaded_by_user_id)->toBe((string) $player->getKey())
        ->and(Storage::disk('media')->exists($item->path))->toBeTrue()
        ->and(app(MediaLibrary::class)->urlFor($mediaId))->toBeNull();

    // The one public door answers 404, with or without a variant.
    $this->get('/media/'.$mediaId)->assertNotFound();
    $this->get('/media/'.$mediaId.'/thumb')->assertNotFound();
});

it('lets a report carry the protected proof it uploaded', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Storage::fake('media');

    [$competition, $match, $sides, $proof, $members] = competitionMatchWithProof((string) $brand->getKey());

    $report = MatchResultReport::query()->where('competition_match_id', $match->getKey())->sole();

    expect($report->proof_media_id)->toBe($proof)
        ->and($report->entrant_id)->toBe($sides[1])
        ->and($report->reported_by_user_id)->toBe($members[$sides[1]])
        ->and(Entrant::query()->whereKey($sides[1])->value('competition_id'))->toBe($competition->id)
        ->and(MediaItem::withoutBrandScope()->findOrFail($proof)->access)->toBe(MediaAccess::Protected);
});
