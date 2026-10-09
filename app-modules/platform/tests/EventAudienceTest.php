<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Models\Admission;
use Konventix\Platform\Audience\EventAudience;
use Konventix\Platform\Audience\EventAudienceContributor;
use Konventix\Registration\Models\Registration;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\ShiftRole;

/**
 * D-AUD-01: "event users" are a valid registration, a ticket or an accepted
 * shift — answered by tagged contributors, failing closed with none bound.
 */
it('fails closed when no contributor is bound', function (): void {
    expect((new EventAudience([]))->includes((string) Str::ulid(), (string) Str::ulid()))->toBeFalse()
        ->and((new EventAudience([]))->eventIdsFor((string) Str::ulid(), (string) Str::ulid()))->toBe([]);
});

it('asks each contributor once per user and event within a request', function (): void {
    $calls = 0;
    $contributor = new class($calls) implements EventAudienceContributor
    {
        public function __construct(private int &$calls) {}

        public function includes(string $userId, string $eventId): bool
        {
            $this->calls++;

            return true;
        }

        public function eventIdsFor(string $userId, string $brandId): array
        {
            return ['b', 'a', 'b'];
        }

        public function userIdsFor(string $eventId): array
        {
            return [];
        }
    };

    $audience = new EventAudience([$contributor]);

    expect($audience->includes('u', 'e'))->toBeTrue()
        ->and($audience->includes('u', 'e'))->toBeTrue()
        ->and($calls)->toBe(1)
        ->and($audience->eventIdsFor('u', 'brand'))->toBe(['a', 'b']);
});

it('counts a confirmed registration, a held ticket and an accepted shift, and nothing else', function (): void {
    $brand = $this->withBrand();
    $registrant = (string) Str::ulid();
    $holder = (string) Str::ulid();
    $crew = (string) Str::ulid();
    $stranger = (string) Str::ulid();

    $confirmed = Registration::factory()->forRegistrant($registrant)->confirmed()->create();
    $eventId = $confirmed->event_id;
    Registration::factory()->forRegistrant($stranger)->create(['event_id' => $eventId]); // submitted only
    Admission::factory()->assigned($holder)->create(['event_id' => $eventId]);
    Admission::factory()->assigned($stranger)->revoked()->create(['event_id' => $eventId]);
    $shift = Shift::factory()->create(['event_id' => $eventId]);
    $role = ShiftRole::factory()->create(['shift_id' => $shift->id]);
    Assignment::factory()->create(['shift_id' => $shift->id, 'shift_role_id' => $role->id, 'user_id' => $crew, 'state' => AssignmentState::Accepted]);
    Assignment::factory()->create(['shift_id' => $shift->id, 'shift_role_id' => $role->id, 'user_id' => $stranger, 'state' => AssignmentState::Declined]);

    $audience = app(EventAudience::class);

    expect($audience->includes($registrant, $eventId))->toBeTrue()
        ->and($audience->includes($holder, $eventId))->toBeTrue()
        ->and($audience->includes($crew, $eventId))->toBeTrue()
        ->and($audience->includes($stranger, $eventId))->toBeFalse()
        ->and($audience->eventIdsFor($crew, (string) $brand->getKey()))->toBe([$eventId])
        ->and($audience->eventIdsFor($holder, (string) $brand->getKey()))->toBe([$eventId]);
});

it('forgets its memo at the request boundary', function (): void {
    $first = app(EventAudience::class);
    app()->forgetScopedInstances();

    expect(app(EventAudience::class))->not->toBe($first);
});

it('lists every person of an event once, across registrations, tickets and shifts', function (): void {
    $this->withBrand();
    $registrant = (string) Str::ulid();
    $holder = (string) Str::ulid();
    $crew = (string) Str::ulid();
    $stranger = (string) Str::ulid();

    $confirmed = Registration::factory()->forRegistrant($registrant)->confirmed()->create();
    $eventId = $confirmed->event_id;
    Registration::factory()->forRegistrant($stranger)->create(['event_id' => $eventId]); // submitted only
    Admission::factory()->assigned($holder)->create(['event_id' => $eventId]);
    Admission::factory()->assigned($registrant)->create(['event_id' => $eventId]); // both ways in: once
    Admission::factory()->assigned($stranger)->revoked()->create(['event_id' => $eventId]);
    $shift = Shift::factory()->create(['event_id' => $eventId]);
    $role = ShiftRole::factory()->create(['shift_id' => $shift->id]);
    Assignment::factory()->create(['shift_id' => $shift->id, 'shift_role_id' => $role->id, 'user_id' => $crew, 'state' => AssignmentState::Accepted]);
    Assignment::factory()->create(['shift_id' => $shift->id, 'shift_role_id' => $role->id, 'user_id' => $stranger, 'state' => AssignmentState::Declined]);

    $expected = [$registrant, $holder, $crew];
    sort($expected);

    expect(app(EventAudience::class)->userIdsFor($eventId))->toBe($expected)
        ->and((new EventAudience([]))->userIdsFor($eventId))->toBe([]);
});
