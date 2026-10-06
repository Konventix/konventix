<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Platform\Models\Brand;

/**
 * #285 (spec B8): consent records move with the person; data-subject
 * requests stay where they were filed, and an open one is flagged so the
 * operator finishes it.
 */
it('moves the closed account consents to the survivor', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $consent = Consent::factory()->create(['subject_id' => $closed]);
    $other = Consent::factory()->create();

    // A second brand's consent: the merge runs where BrandScope reads
    // nothing, so only `withoutBrandScope()` finds it.
    $this->withBrand(Brand::factory()->create());
    $otherBrandConsent = Consent::factory()->create(['subject_id' => $closed]);

    $report = identityMergeDispatch($survivor, $closed);

    expect($consent->refresh()->subject_id)->toBe($survivor)
        ->and(Consent::withoutBrandScope()->whereKey($otherBrandConsent->getKey())->value('subject_id'))->toBe($survivor)
        ->and($other->refresh()->subject_id)->not->toBe($survivor)
        ->and(identityMergeLines($report, 'compliance'))->toBe([['module' => 'compliance', 'what' => 'Consent records', 'count' => 2]]);
});

it('leaves data-subject requests behind and flags only the open ones', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $open = DataSubjectRequest::factory()->create(['subject_id' => $closed, 'subject_email' => null, 'state' => DataSubjectRequestState::InProgress]);
    $done = DataSubjectRequest::factory()->create(['subject_id' => $closed, 'subject_email' => null, 'state' => DataSubjectRequestState::Fulfilled]);

    $report = identityMergeDispatch($survivor, $closed);

    expect($open->refresh()->subject_id)->toBe($closed)
        ->and($done->refresh()->subject_id)->toBe($closed)
        ->and(identityMergeLines($report, 'compliance', 'conflicts'))->toBe([[
            'module' => 'compliance',
            'what' => 'Open data-subject request',
            'resolution' => 'Stays with the closed account; finish it there.',
        ]]);
});

it('moves nothing when the merge is delivered again', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    Consent::factory()->create(['subject_id' => $closed]);

    identityMergeDispatch($survivor, $closed);

    expect(identityMergeDispatch($survivor, $closed)->toArray()['moved'])->toBe([])
        ->and(Consent::withoutBrandScope()->where('subject_id', $survivor)->count())->toBe(1);
});
