<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Identity\Actions\MergeUserAccounts;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceCompetitionEntrant;

/**
 * #285 (spec B8): seat claims, the seating copy of the person's tickets
 * and places an operator reserved under their own account follow a merge.
 * A booking held by a registration names a registration, not a person,
 * and a plan's `created_by` is authorship — both stay.
 */
it('moves claims, seating tickets and operator-held places', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $claim = ResourceClaim::factory()->forRegistrant($closed)->create();
    $ticket = seatingAdmission((string) Str::ulid(), (string) Str::ulid(), holderUserId: $closed, buyerUserId: $closed);
    $reserved = ResourceBooking::factory()->create(['holder_type' => ResourceBooking::HOLDER_OPERATOR, 'holder_id' => $closed]);
    $registrationHeld = ResourceBooking::factory()->create(['holder_type' => ResourceBooking::HOLDER_REGISTRATION, 'holder_id' => $closed]);
    $plan = Plan::factory()->create(['created_by' => $closed]);

    // The merge runs on the operator host, where BrandScope reads nothing:
    // rows of a second brand must move as well.
    $other = Brand::factory()->create();
    $this->withBrand($other);
    $otherClaim = ResourceClaim::factory()->forRegistrant($closed)->create();
    $otherTicket = seatingAdmission((string) Str::ulid(), (string) Str::ulid(), holderUserId: $closed, buyerUserId: $closed);
    $otherReserved = ResourceBooking::factory()->create(['holder_type' => ResourceBooking::HOLDER_OPERATOR, 'holder_id' => $closed]);
    $this->withBrand($brand);

    $report = identityMergeDispatch($survivor, $closed);

    expect(ResourceClaim::withoutBrandScope()->find($claim->getKey())->registrant_user_id)->toBe($survivor)
        ->and(ResourceClaim::withoutBrandScope()->find($otherClaim->getKey())->registrant_user_id)->toBe($survivor)
        ->and(ResourceAdmission::withoutBrandScope()->find($ticket->getKey())->holder_user_id)->toBe($survivor)
        ->and(ResourceAdmission::withoutBrandScope()->find($ticket->getKey())->buyer_user_id)->toBe($survivor)
        ->and(ResourceAdmission::withoutBrandScope()->find($otherTicket->getKey())->holder_user_id)->toBe($survivor)
        ->and(ResourceAdmission::withoutBrandScope()->find($otherTicket->getKey())->buyer_user_id)->toBe($survivor)
        ->and(ResourceBooking::withoutBrandScope()->find($reserved->getKey())->holder_id)->toBe($survivor)
        ->and(ResourceBooking::withoutBrandScope()->find($otherReserved->getKey())->holder_id)->toBe($survivor)
        ->and(ResourceBooking::withoutBrandScope()->find($registrationHeld->getKey())->holder_id)->toBe($closed)
        ->and(Plan::withoutBrandScope()->find($plan->getKey())->created_by)->toBe($closed)
        ->and(collect(identityMergeLines($report, 'resources'))->pluck('count', 'what')->all())->toBe([
            'Seat claims' => 2,
            'Seating tickets held' => 2,
            'Seating tickets bought' => 2,
            'Places reserved by the person' => 2,
        ]);

    expect(identityMergeDispatch($survivor, $closed)->toArray())->toBe(['moved' => [], 'conflicts' => []]);
});

it('previews a merge without moving anything', function (): void {
    $this->withBrand();
    $survivor = User::factory()->create(['email' => 'kept@resourcesmerge.test']);
    $closed = User::factory()->create(['email' => 'closed@resourcesmerge.test']);
    $admin = User::factory()->create();
    $claim = ResourceClaim::factory()->forRegistrant((string) $closed->getKey())->create();
    $ticket = seatingAdmission((string) Str::ulid(), (string) Str::ulid(), holderUserId: (string) $closed->getKey(), buyerUserId: (string) $closed->getKey());
    $reserved = ResourceBooking::factory()->create(['holder_type' => ResourceBooking::HOLDER_OPERATOR, 'holder_id' => (string) $closed->getKey()]);

    $report = app(MergeUserAccounts::class)->preview($survivor, 'closed@resourcesmerge.test', $admin);

    expect(collect(identityMergeLines($report, 'resources'))->pluck('count', 'what')->all())->toBe([
        'Seat claims' => 1,
        'Seating tickets held' => 1,
        'Seating tickets bought' => 1,
        'Places reserved by the person' => 1,
    ])
        ->and($claim->refresh()->registrant_user_id)->toBe((string) $closed->getKey())
        ->and(ResourceAdmission::withoutBrandScope()->find($ticket->getKey())->holder_user_id)->toBe((string) $closed->getKey())
        ->and($reserved->refresh()->holder_id)->toBe((string) $closed->getKey());
});

it('moves the person on the seat overlay\'s tournament rosters, once when both accounts were on one (F3d)', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $eventId = (string) Str::ulid();
    $one = ['entrantId' => (string) Str::ulid(), 'competitionId' => (string) Str::ulid(), 'teamId' => (string) Str::ulid(), 'eventId' => $eventId];
    $both = ['entrantId' => (string) Str::ulid(), 'competitionId' => (string) Str::ulid(), 'teamId' => (string) Str::ulid(), 'eventId' => $eventId];
    $untouched = ['entrantId' => (string) Str::ulid(), 'competitionId' => (string) Str::ulid(), 'teamId' => (string) Str::ulid(), 'eventId' => $eventId];
    seatingEntrantRegistered($brand->getKey(), $one, [$closed, 'mate'], teamName: 'Fragzone');
    seatingEntrantRegistered($brand->getKey(), $both, [$survivor, $closed], teamName: 'Duo');
    seatingEntrantRegistered($brand->getKey(), $untouched, ['mate'], teamName: 'Solo');

    $report = identityMergeDispatch($survivor, $closed);

    expect(ResourceCompetitionEntrant::withoutBrandScope()->findOrFail($one['entrantId'])->member_user_ids)->toBe([$survivor, 'mate'])
        ->and(ResourceCompetitionEntrant::withoutBrandScope()->findOrFail($both['entrantId'])->member_user_ids)->toBe([$survivor])
        ->and(ResourceCompetitionEntrant::withoutBrandScope()->findOrFail($untouched['entrantId'])->member_user_ids)->toBe(['mate'])
        ->and(collect(identityMergeLines($report, 'resources'))->pluck('count', 'what')->all())->toBe([
            'Tournament rosters (seat plan)' => 2,
        ]);
});
