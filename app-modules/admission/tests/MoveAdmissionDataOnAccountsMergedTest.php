<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionClaimLink;
use Konventix\Admission\Models\EventPresence;
use Konventix\Platform\Models\Brand;

/**
 * #285 (spec B8): the person's tickets — held and bought — claimed links
 * and presence move to the survivor. Presence is one row per person and
 * event; on a shared event the survivor's row stays.
 */
it('moves held and bought tickets, claimed links and presence', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $friend = (string) Str::ulid();
    $mine = Admission::factory()->create(['holder_user_id' => $closed, 'buyer_user_id' => $closed]);
    $boughtForFriend = Admission::factory()->create(['holder_user_id' => $friend, 'buyer_user_id' => $closed]);
    $link = AdmissionClaimLink::factory()->claimed($closed)->create(['admission_id' => $mine->getKey()]);
    $presence = EventPresence::factory()->create(['user_id' => $closed, 'admission_id' => $mine->getKey(), 'event_id' => $mine->event_id]);

    // A second brand's rows: the merge runs where BrandScope reads nothing,
    // so only `withoutBrandScope()` finds them.
    $this->withBrand(Brand::factory()->create());
    $otherTicket = Admission::factory()->create(['holder_user_id' => $closed, 'buyer_user_id' => $closed]);
    $otherLink = AdmissionClaimLink::factory()->claimed($closed)->create(['admission_id' => $otherTicket->getKey()]);
    $otherPresence = EventPresence::factory()->create(['user_id' => $closed, 'admission_id' => $otherTicket->getKey(), 'event_id' => $otherTicket->event_id]);

    $report = identityMergeDispatch($survivor, $closed);

    expect($mine->refresh()->holder_user_id)->toBe($survivor)
        ->and($mine->buyer_user_id)->toBe($survivor)
        ->and($boughtForFriend->refresh()->holder_user_id)->toBe($friend)
        ->and($boughtForFriend->buyer_user_id)->toBe($survivor)
        ->and($link->refresh()->claimed_by_user_id)->toBe($survivor)
        ->and($presence->refresh()->user_id)->toBe($survivor)
        ->and(Admission::withoutBrandScope()->whereKey($otherTicket->getKey())->value('holder_user_id'))->toBe($survivor)
        ->and(AdmissionClaimLink::withoutBrandScope()->whereKey($otherLink->getKey())->value('claimed_by_user_id'))->toBe($survivor)
        ->and(EventPresence::withoutBrandScope()->whereKey($otherPresence->getKey())->value('user_id'))->toBe($survivor)
        ->and(identityMergeLines($report, 'admission'))->toBe([
            ['module' => 'admission', 'what' => 'Tickets held', 'count' => 2],
            ['module' => 'admission', 'what' => 'Tickets bought', 'count' => 3],
            ['module' => 'admission', 'what' => 'Claimed ticket links', 'count' => 2],
            ['module' => 'admission', 'what' => 'Event presence', 'count' => 2],
        ]);
});

it('keeps the survivor presence on an event both accounts were at', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $eventId = (string) Str::ulid();
    $kept = EventPresence::factory()->create(['event_id' => $eventId, 'user_id' => $survivor]);
    $dropped = EventPresence::factory()->create(['event_id' => $eventId, 'user_id' => $closed]);

    $report = identityMergeDispatch($survivor, $closed);

    expect(EventPresence::withoutBrandScope()->whereKey($dropped->getKey())->exists())->toBeFalse()
        ->and($kept->refresh()->user_id)->toBe($survivor)
        ->and(identityMergeLines($report, 'admission', 'conflicts'))->toBe([[
            'module' => 'admission',
            'what' => 'Presence at an event',
            'resolution' => "Kept the surviving account's entry; the closed account's duplicate was removed.",
        ]]);
});

it('changes nothing when the merge is delivered again', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    Admission::factory()->create(['holder_user_id' => $closed]);

    identityMergeDispatch($survivor, $closed);

    expect(identityMergeDispatch($survivor, $closed)->toArray())->toBe(['moved' => [], 'conflicts' => []]);
});
