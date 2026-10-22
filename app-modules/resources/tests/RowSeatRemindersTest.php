<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\CheckInFromConsole;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Enums\ReentryPolicy;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Events\MessageQueued;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Templates\TemplateRenderer;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Actions\RemindRowSeats;
use Konventix\Resources\Data\RowSeatReminderMailData;
use Konventix\Resources\Data\RowSeatUnpickedMailData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\RowReminderStage;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\ResourceRowReminder;
use Konventix\Resources\Support\RowReminderClock;
use Konventix\Resources\Support\UnseatedTickets;

/**
 * The row-seat reminders (#614, D-RES-13, design §8): at 09:00 on the event's
 * own clock, seven days and one day before the start, every holder of a row
 * ticket's ticket without a seat and the buyer of tickets without a holder
 * get one `resources.row-seat-reminder` — once per claim, person and stage,
 * row tickets only, never after the start. The clock is 2027-06-15 10:00 in
 * Berlin (08:00 UTC), so the mornings are 2027-06-08 and 2027-06-14 at
 * 07:00 UTC unless a test says otherwise.
 *
 * Helper names prefixed `rowRemind*` (Pest helpers are process-global).
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('resources');
    Queue::fake([SendQueuedMessage::class]);
});

/**
 * An event with a plan and one row of eight, and the window's zone.
 *
 * @return array{eventId: string, brandId: string, rowId: string, places: list<resource>, type: ResourceType}
 */
function rowRemindScene(Brand $brand, string $startsAt = '2027-06-15 10:00:00', string $zone = 'Europe/Berlin', string $label = 'Reihe 3'): array
{
    $eventId = (string) Str::ulid();
    seatingProjectWindow($eventId, $brand->id, $startsAt, '2027-06-17 18:00:00', $zone, 'SXLan 2027');
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId, ['published_at' => now()]);
    ['row' => $row, 'places' => $places] = seatingRowOfPlaces($plan, $type, 8, $label);

    return ['eventId' => $eventId, 'brandId' => $brand->id, 'rowId' => $row->id, 'places' => $places, 'type' => $type];
}

/** A row claim that holds its row, as the checkout and the confirmation leave it. */
function rowRemindClaim(array $scene, ?string $registrationId = null, ?string $groupName = null): ResourceClaim
{
    return ResourceClaim::factory()
        ->forEvent($scene['eventId'])
        ->forRegistration($registrationId ?? (string) Str::ulid())
        ->forRow($scene['rowId'], 6, 8, $groupName)
        ->placed()
        ->create(['quantity' => 8, 'confirmed_at' => now()]);
}

/** A person the mail pipeline can write to. */
function rowRemindUser(Brand $brand, string $name = 'Anna Beispiel', string $locale = 'de'): User
{
    $user = User::factory()->create(['name' => $name]);

    event(new UserRegistered(
        userId: $user->id,
        brandId: $brand->id,
        email: $user->email,
        displayName: $user->name,
        username: $user->username,
        locale: $locale,
        registeredAt: now()->toIso8601String(),
    ));
    // The brand's language speaks for everyone who follows it; this person has chosen theirs.
    $user->forceFill(['locale' => $locale])->save();

    return $user;
}

/** A ticket of a registration, last changed `$changed` (before the first morning by default). */
function rowRemindTicket(ResourceClaim $claim, ?string $holderId, ?string $buyerId, string $changed = '2027-05-01 12:00:00', string $state = ResourceAdmission::STATE_ISSUED): ResourceAdmission
{
    $ticket = seatingAdmission($claim->registration_id, $claim->event_id, $holderId, $buyerId, $state);
    ResourceAdmission::withoutBrandScope()->whereKey($ticket->id)->update(['created_at' => $changed, 'updated_at' => $changed]);

    return $ticket->refresh();
}

/** Seats a ticket: a confirmed booking of the claim bound to it. */
function rowRemindSeat(array $scene, ResourceClaim $claim, ResourceAdmission $ticket, int $place = 0, BookingState $state = BookingState::Confirmed): void
{
    $booking = seatingBooking($scene['places'][$place], seatingWindow($scene['eventId']), $claim->registration_id, $claim, $state);
    $booking->forceFill(['admission_id' => $ticket->id])->save();
}

/** Runs the sweep at `$utc`, the way the scheduler does. */
function rowRemindSweep(string $utc): void
{
    test()->travelTo(CarbonImmutable::parse($utc, 'UTC'));
    test()->artisan('resources:remind-row-seats')->assertSuccessful();
}

/** @return list<SendMessageData> */
function rowRemindMails(): array
{
    return Queue::pushed(SendQueuedMessage::class)
        ->filter(fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'resources.row-seat-reminder')
        ->map(fn (SendQueuedMessage $job): SendMessageData => $job->message)
        ->values()
        ->all();
}

// --- the clock ------------------------------------------------------------

it('is due at nine on the event\'s clock, seven days and one day before the day it starts on', function (string $wallClock, string $zone, string $sevenUtc, string $oneUtc): void {
    $start = CarbonImmutable::parse($wallClock, $zone);

    expect(RowReminderClock::dueAt($start, $zone, RowReminderStage::SevenDays)->utc()->format('Y-m-d H:i'))->toBe($sevenUtc)
        ->and(RowReminderClock::dueAt($start, $zone, RowReminderStage::OneDay)->utc()->format('Y-m-d H:i'))->toBe($oneUtc);
})->with([
    'Berlin, summer time' => ['2027-06-15 10:00:00', 'Europe/Berlin', '2027-06-08 07:00', '2027-06-14 07:00'],
    'Berlin, winter time' => ['2027-12-15 10:00:00', 'Europe/Berlin', '2027-12-08 08:00', '2027-12-14 08:00'],
    'New York' => ['2027-06-15 10:00:00', 'America/New_York', '2027-06-08 13:00', '2027-06-14 13:00'],
    'Tokyo' => ['2027-06-15 10:00:00', 'Asia/Tokyo', '2027-06-08 00:00', '2027-06-14 00:00'],
    'an event just after midnight is reminded the calendar days before' => ['2027-06-15 00:30:00', 'Europe/Berlin', '2027-06-08 07:00', '2027-06-14 07:00'],
    'an event late in the evening is reminded the calendar days before, not 24 hours' => ['2027-06-15 23:30:00', 'Europe/Berlin', '2027-06-08 07:00', '2027-06-14 07:00'],
    // Berlin turns its clocks forward in the night of Sunday 28 March 2027: for
    // a Monday start the day before is that Sunday, already on summer time; for
    // a Sunday start it is the Saturday, still on winter time.
    'the Monday after the clocks went forward: the Sunday morning is summer time' => ['2027-03-29 10:00:00', 'Europe/Berlin', '2027-03-22 08:00', '2027-03-28 07:00'],
    'the Sunday the clocks go forward: Saturday is still winter time' => ['2027-03-28 14:00:00', 'Europe/Berlin', '2027-03-21 08:00', '2027-03-27 08:00'],
    // ... and back in the night of Sunday 31 October 2027.
    'the Monday after the clocks went back' => ['2027-11-01 10:00:00', 'Europe/Berlin', '2027-10-25 07:00', '2027-10-31 08:00'],
]);

it('counts the latest morning that has come, and nothing before the first or from the start', function (): void {
    $start = CarbonImmutable::parse('2027-06-15 10:00:00', 'Europe/Berlin');
    $at = fn (string $utc): ?string => RowReminderClock::activeStage($start, 'Europe/Berlin', CarbonImmutable::parse($utc, 'UTC'))?->value;

    expect($at('2027-06-08 06:59:59'))->toBeNull()
        ->and($at('2027-06-08 07:00:00'))->toBe('7d')
        ->and($at('2027-06-13 12:00:00'))->toBe('7d')
        ->and($at('2027-06-14 06:59:59'))->toBe('7d')
        ->and($at('2027-06-14 07:00:00'))->toBe('1d')
        ->and($at('2027-06-15 07:59:59'))->toBe('1d')
        // The event starts at 08:00 UTC.
        ->and($at('2027-06-15 08:00:00'))->toBeNull()
        ->and($at('2027-06-20 12:00:00'))->toBeNull();
});

// --- the sweep --------------------------------------------------------------

it('reminds a holder without a seat once per stage, at nine in the morning of the event\'s world', function (): void {
    $scene = rowRemindScene($this->brand);
    $claim = rowRemindClaim($scene, groupName: 'Die Kellerkinder');
    $holder = rowRemindUser($this->brand);
    $ticket = rowRemindTicket($claim, $holder->id, $holder->id);

    // 08:59 in Berlin: not yet.
    rowRemindSweep('2027-06-08 06:59:00');
    expect(rowRemindMails())->toBe([]);

    // Nine o'clock sharp, seven days before.
    rowRemindSweep('2027-06-08 07:00:00');
    [$message] = rowRemindMails();
    $payload = $message->payload->toArray();
    $body = app(TemplateRenderer::class)->render($message)->body;

    expect($message->recipientId)->toBe($holder->id)
        ->and($message->topicKey)->toBeNull()
        ->and($payload['rowLabel'])->toBe('Reihe 3')
        ->and($payload['eventName'])->toBe('SXLan 2027')
        ->and($payload['eventStartsAt'])->toContain('10:00')->toContain('CEST')
        ->and($payload['groupName'])->toBe('Die Kellerkinder')
        ->and($payload['seatsToPick'])->toBe(1)
        ->and($payload['notHandedOut'])->toBe(0)
        ->and($payload['pickUrl'])->toEndWith('/my/admissions/'.$ticket->id.'/seat')
        ->and($payload['ticketsUrl'])->toBeNull()
        ->and($body)->toContain('Reihe 3')
        ->and($body)->toContain('Die Kellerkinder')
        ->and($body)->toContain('Platz wählen')
        ->and($body)->not->toContain('weitergegeben');

    // Never again for the stage: not on the next tick, not later in the week.
    rowRemindSweep('2027-06-08 07:15:00');
    rowRemindSweep('2027-06-10 12:00:00');
    expect(rowRemindMails())->toHaveCount(1);

    // The day before: the second stage, once.
    rowRemindSweep('2027-06-14 07:00:00');
    rowRemindSweep('2027-06-14 07:15:00');
    rowRemindSweep('2027-06-15 06:00:00');

    $mails = rowRemindMails();
    $receipts = ResourceRowReminder::withoutBrandScope()->where('claim_id', $claim->id)->orderBy('stage')->get();

    expect($mails)->toHaveCount(2)
        ->and($receipts->pluck('stage')->all())->toBe(['1d', '7d'])
        ->and($receipts->pluck('user_id')->unique()->all())->toBe([$holder->id])
        // ... and counted (ADR-0059).
        ->and(seatingMetricsRendered())->toContain('konventix_resource_row_reminders_total{brand="'.$this->brand->slug.'",stage="7d",outcome="sent"} 1')
        ->and(seatingMetricsRendered())->toContain('konventix_resource_row_reminders_total{brand="'.$this->brand->slug.'",stage="1d",outcome="sent"} 1');
});

it('reminds nobody once the event has started', function (): void {
    $scene = rowRemindScene($this->brand);
    $claim = rowRemindClaim($scene);
    $holder = rowRemindUser($this->brand);
    rowRemindTicket($claim, $holder->id, $holder->id);

    // 08:00 UTC is 10:00 Berlin: a sweep that never ran cannot catch up.
    rowRemindSweep('2027-06-15 08:00:00');
    rowRemindSweep('2027-06-16 07:00:00');

    expect(rowRemindMails())->toBe([]);
});

it('keeps nine o\'clock across the clock change', function (): void {
    $scene = rowRemindScene($this->brand, '2027-03-29 10:00:00');
    $claim = rowRemindClaim($scene);
    $holder = rowRemindUser($this->brand);
    rowRemindTicket($claim, $holder->id, $holder->id, '2027-02-01 12:00:00');

    // Sunday 28 March, the day the clocks went forward: 09:00 is CEST, 07:00 UTC.
    // The one-day stage is not due an hour earlier; the seven-day one has been.
    rowRemindSweep('2027-03-28 06:59:00');
    expect(array_map(fn (SendMessageData $m): string => $m->payload->toArray()['rowLabel'], rowRemindMails()))->toBe(['Reihe 3'])
        ->and(ResourceRowReminder::withoutBrandScope()->pluck('stage')->all())->toBe(['7d']);

    rowRemindSweep('2027-03-28 07:00:00');
    expect(ResourceRowReminder::withoutBrandScope()->orderBy('stage')->pluck('stage')->all())->toBe(['1d', '7d']);
});

it('asks each event\'s zone: nine in New York is not nine in Berlin', function (): void {
    $scene = rowRemindScene($this->brand, '2027-06-15 10:00:00', 'America/New_York');
    $claim = rowRemindClaim($scene);
    $holder = rowRemindUser($this->brand);
    rowRemindTicket($claim, $holder->id, $holder->id);

    // 07:00 UTC is 09:00 Berlin and 03:00 New York.
    rowRemindSweep('2027-06-08 07:00:00');
    expect(rowRemindMails())->toBe([]);

    // 13:00 UTC is 09:00 in New York.
    rowRemindSweep('2027-06-08 13:00:00');
    expect(rowRemindMails())->toHaveCount(1);
});

it('sends only the latest stage after an outage, not both', function (): void {
    $scene = rowRemindScene($this->brand);
    $claim = rowRemindClaim($scene);
    $holder = rowRemindUser($this->brand);
    rowRemindTicket($claim, $holder->id, $holder->id);

    // Both mornings have come when the sweep first runs.
    rowRemindSweep('2027-06-14 12:00:00');
    rowRemindSweep('2027-06-14 12:15:00');

    expect(rowRemindMails())->toHaveCount(1)
        ->and(ResourceRowReminder::withoutBrandScope()->pluck('stage')->all())->toBe(['1d']);
});

it('does not remind a holder who has picked a seat, and does a holder whose seat was given up', function (): void {
    $scene = rowRemindScene($this->brand);
    $claim = rowRemindClaim($scene);
    $seated = rowRemindUser($this->brand, 'Berta Sitzt');
    $open = rowRemindUser($this->brand, 'Hans Hat-keinen');
    $gaveUp = rowRemindUser($this->brand, 'Gerda Gab-auf');
    $seatedTicket = rowRemindTicket($claim, $seated->id, $seated->id);
    rowRemindTicket($claim, $open->id, $seated->id);
    $gaveUpTicket = rowRemindTicket($claim, $gaveUp->id, $seated->id);
    rowRemindSeat($scene, $claim, $seatedTicket, 0);
    // A released booking is no seat.
    rowRemindSeat($scene, $claim, $gaveUpTicket, 1, BookingState::Released);

    rowRemindSweep('2027-06-08 07:00:00');

    $recipients = array_map(fn (SendMessageData $message): ?string => $message->recipientId, rowRemindMails());

    expect($recipients)->toHaveCount(2)
        ->and($recipients)->toContain($open->id, $gaveUp->id)
        ->and($recipients)->not->toContain($seated->id);
});

it('reminds the buyer of tickets nobody holds, in one mail with their own seat to pick', function (): void {
    $scene = rowRemindScene($this->brand);
    $claim = rowRemindClaim($scene);
    $buyer = rowRemindUser($this->brand, 'Käthe Käuferin', 'en');
    $friend = rowRemindUser($this->brand, 'Fritz Freund');
    rowRemindTicket($claim, $buyer->id, $buyer->id);
    rowRemindTicket($claim, $friend->id, $buyer->id);
    rowRemindTicket($claim, null, $buyer->id);
    rowRemindTicket($claim, null, $buyer->id);
    rowRemindTicket($claim, null, $buyer->id);

    rowRemindSweep('2027-06-08 07:00:00');

    $mails = collect(rowRemindMails())->keyBy('recipientId');
    $buyerMail = $mails[$buyer->id];
    $payload = $buyerMail->payload->toArray();
    $body = app(TemplateRenderer::class)->render($buyerMail)->body;

    // One mail each: the buyer holds a ticket and has three to hand out.
    expect($mails)->toHaveCount(2)
        ->and($payload['seatsToPick'])->toBe(1)
        ->and($payload['notHandedOut'])->toBe(3)
        ->and($payload['ticketsUrl'])->toEndWith('/my/registrations/'.$claim->registration_id)
        ->and($buyerMail->recipientLocale)->toBe('en')
        ->and($body)->toContain('You have not picked your seat in this row yet')
        ->and($body)->toContain('3 tickets of your registration have not been handed on yet')
        ->and($mails[$friend->id]->payload->toArray()['notHandedOut'])->toBe(0)
        ->and($mails[$friend->id]->payload->toArray()['ticketsUrl'])->toBeNull();
});

it('reminds a buyer who holds nothing, about the tickets to hand out only', function (): void {
    $scene = rowRemindScene($this->brand);
    $claim = rowRemindClaim($scene);
    $buyer = rowRemindUser($this->brand);
    rowRemindTicket($claim, null, $buyer->id);
    rowRemindTicket($claim, null, $buyer->id);

    rowRemindSweep('2027-06-08 07:00:00');

    [$message] = rowRemindMails();
    $payload = $message->payload->toArray();
    $body = app(TemplateRenderer::class)->render($message)->body;

    expect(rowRemindMails())->toHaveCount(1)
        ->and($payload['seatsToPick'])->toBe(0)
        ->and($payload['pickUrl'])->toBeNull()
        ->and($payload['notHandedOut'])->toBe(2)
        ->and($body)->toContain('2 Tickets deiner Anmeldung sind noch nicht weitergegeben')
        ->and($body)->not->toContain('keinen Platz gewählt');
});

it('leaves a ticket that changed after the stage\'s morning to the next stage', function (): void {
    $scene = rowRemindScene($this->brand);
    $claim = rowRemindClaim($scene);
    $early = rowRemindUser($this->brand, 'Erika Früh');
    $late = rowRemindUser($this->brand, 'Lena Spät');
    rowRemindTicket($claim, $early->id, $early->id);
    // Handed out at 10:00 Berlin on the first morning, an hour after it came.
    rowRemindTicket($claim, $late->id, $early->id, '2027-06-08 08:00:00');

    rowRemindSweep('2027-06-08 09:00:00');
    expect(array_map(fn (SendMessageData $m): ?string => $m->recipientId, rowRemindMails()))->toBe([$early->id]);

    // The day before, both are asked: the late one has the same ticket since the first stage.
    rowRemindSweep('2027-06-14 07:00:00');
    $recipients = array_map(fn (SendMessageData $m): ?string => $m->recipientId, rowRemindMails());

    expect($recipients)->toHaveCount(3)
        ->and(array_count_values(array_filter($recipients)))->toBe([$early->id => 2, $late->id => 1]);
});

it('reminds for row tickets only, for confirmed registrations only, and not for a cancelled event', function (): void {
    $scene = rowRemindScene($this->brand);
    $holder = rowRemindUser($this->brand);

    // A single ticket's claim: picks after confirmation, never reminded.
    $single = seatingClaim($scene['eventId'], (string) Str::ulid(), $holder->id, [$scene['type']->id], 2, ClaimState::Placed);
    rowRemindTicket($single, $holder->id, $holder->id);

    // A row ticket awaiting a bank transfer: no admissions yet, nobody to remind.
    rowRemindClaim($scene)->forceFill(['awaiting' => 'bank_transfer', 'settlement_due_on' => '2027-06-01'])->save();

    // A row ticket whose registration was cancelled: the claim is released; and one without a row.
    $released = rowRemindClaim($scene);
    $released->forceFill(['state' => ClaimState::Released])->save();
    rowRemindTicket($released, $holder->id, $holder->id);
    $unplaced = rowRemindClaim($scene);
    $unplaced->forceFill(['state' => ClaimState::Unplaced])->save();
    rowRemindTicket($unplaced, $holder->id, $holder->id);

    // A revoked ticket of a standing row claim.
    $standing = rowRemindClaim($scene);
    rowRemindTicket($standing, $holder->id, $holder->id, state: ResourceAdmission::STATE_REVOKED);

    rowRemindSweep('2027-06-08 07:00:00');
    expect(rowRemindMails())->toBe([]);

    // The one that is due: a standing row ticket... of a cancelled event.
    rowRemindTicket($standing, $holder->id, $holder->id);
    ResourceEventWindow::withoutBrandScope()->where('event_id', $scene['eventId'])->update(['cancelled_at' => '2027-06-02 12:00:00']);
    rowRemindSweep('2027-06-08 07:15:00');
    expect(rowRemindMails())->toBe([]);

    ResourceEventWindow::withoutBrandScope()->where('event_id', $scene['eventId'])->update(['cancelled_at' => null]);
    rowRemindSweep('2027-06-08 07:30:00');
    expect(rowRemindMails())->toHaveCount(1);
});

it('sends nothing for a brand that has Resources switched off', function (): void {
    $other = Brand::factory()->create();
    $scene = rowRemindScene($other);
    $claim = rowRemindClaim($scene);
    $holder = rowRemindUser($other);
    rowRemindTicket($claim, $holder->id, $holder->id);

    rowRemindSweep('2027-06-08 07:00:00');

    expect(rowRemindMails())->toBe([]);
});

it('does not send twice when a run finds the receipt another run wrote', function (): void {
    $scene = rowRemindScene($this->brand);
    $claim = rowRemindClaim($scene);
    $holder = rowRemindUser($this->brand);
    rowRemindTicket($claim, $holder->id, $holder->id);

    // Two overlapping runs in the same instant: the second recomputes under
    // the claim's lock, finds the receipt the first wrote and sends nothing.
    $this->travelTo(CarbonImmutable::parse('2027-06-08 07:00:00', 'UTC'));
    $first = app(RemindRowSeats::class)->handle();
    $second = app(RemindRowSeats::class)->handle();

    expect($first)->toBe(1)
        ->and($second)->toBe(0)
        ->and(rowRemindMails())->toHaveCount(1)
        ->and(ResourceRowReminder::withoutBrandScope()->count())->toBe(1);

    // A receipt written elsewhere (another worker, a run that is still sending) is respected too.
    $other = rowRemindUser($this->brand, 'Otto Zweiter');
    rowRemindTicket($claim, $other->id, $holder->id);
    $receipt = new ResourceRowReminder(['claim_id' => $claim->id, 'user_id' => $other->id, 'stage' => '7d', 'sent_at' => now()]);
    $receipt->forceFill(['brand_id' => $this->brand->id])->save();

    expect(app(RemindRowSeats::class)->handle())->toBe(0)
        ->and(rowRemindMails())->toHaveCount(1);
});

it('gives the receipt back when the mail threw, and keeps it when the person cannot be written to', function (): void {
    $scene = rowRemindScene($this->brand);
    $claim = rowRemindClaim($scene);
    $holder = rowRemindUser($this->brand);
    rowRemindTicket($claim, $holder->id, $holder->id);

    // The transport blew up after the message was accepted: the receipt is
    // given back, so the next tick tries again.
    $failing = true;
    Event::listen(MessageQueued::class, function () use (&$failing): void {
        if ($failing) {
            throw new LogicException('queue down');
        }
    });

    rowRemindSweep('2027-06-08 07:00:00');
    expect(ResourceRowReminder::withoutBrandScope()->count())->toBe(0)
        ->and(seatingMetricsRendered())->toContain('outcome="failed"} 1');

    $failing = false;
    $before = count(rowRemindMails());
    rowRemindSweep('2027-06-08 07:15:00');
    rowRemindSweep('2027-06-08 07:30:00');

    expect(ResourceRowReminder::withoutBrandScope()->count())->toBe(1)
        ->and(count(rowRemindMails()) - $before)->toBe(1);

    // A person with no address: refused, receipt kept, never retried into a loop.
    $nameless = User::factory()->create();
    rowRemindTicket($claim, $nameless->id, $holder->id);
    $before = count(rowRemindMails());
    rowRemindSweep('2027-06-08 07:45:00');
    rowRemindSweep('2027-06-08 08:00:00');

    expect(ResourceRowReminder::withoutBrandScope()->where('user_id', $nameless->id)->count())->toBe(1)
        ->and(count(rowRemindMails()))->toBe($before)
        ->and(seatingMetricsRendered())->toContain('outcome="refused"} 1');
});

it('lets the system run the sweep and nobody else', function (): void {
    resourcesAssertDenied(RemindRowSeats::class);
});

it('runs as the named system actor from the console command', function (): void {
    $scene = rowRemindScene($this->brand);
    $claim = rowRemindClaim($scene);
    $holder = rowRemindUser($this->brand);
    rowRemindTicket($claim, $holder->id, $holder->id);
    $this->travelTo(CarbonImmutable::parse('2027-06-08 07:00:00', 'UTC'));

    $actors = resourcesActorsWriting(['resource_row_reminders'], fn () => $this->artisan('resources:remind-row-seats')->assertSuccessful());

    expect($actors)->toBe(['resources:row-reminders']);
});

it('is scheduled every quarter hour, offset from the other sweeps', function (): void {
    $entries = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => str_contains((string) $event->command, 'resources:remind-row-seats'));

    expect($entries)->toHaveCount(1)
        ->and($entries->first()->expression)->toBe('6,21,36,51 * * * *')
        // A killed run frees its mutex after a quarter hour, not a day.
        ->and($entries->first()->expiresAt)->toBe(15);
});

it('renders both mails in German and English with everything they promise', function (): void {
    $payload = [
        'recipientName' => 'Erika Musterfrau',
        'eventName' => 'SXLan 2027',
        'eventStartsAt' => '15.06.2027 10:00 CEST',
        'rowLabel' => 'Reihe 3',
        'groupName' => null,
        'seatsToPick' => 2,
        'notHandedOut' => 1,
        'pickUrl' => 'https://example.test/pick',
        'ticketsUrl' => 'https://example.test/tickets',
    ];

    $render = function (string $locale, string $key, array $data): string {
        $dataClass = $key === 'resources.row-seat-reminder'
            ? RowSeatReminderMailData::class
            : RowSeatUnpickedMailData::class;
        $message = new SendMessageData(
            messageId: (string) Str::ulid(),
            brandId: test()->brand->id,
            recipientId: null,
            recipientEmail: 'erika@example.test',
            recipientLocale: $locale,
            templateKey: $key,
            payload: $dataClass::from($data),
            channel: 'mail',
        );
        $rendered = app(TemplateRenderer::class)->render($message);

        return $rendered->subject."\n".$rendered->body;
    };

    $de = $render('de', 'resources.row-seat-reminder', $payload);
    $en = $render('en', 'resources.row-seat-reminder', $payload);

    expect($de)->toContain('Bitte wähle deinen Sitzplatz: SXLan 2027')
        ->and($de)->toContain('Du hast 2 Tickets in dieser Reihe')
        ->and($de)->toContain('Ein Ticket deiner Anmeldung ist noch nicht weitergegeben')
        ->and($de)->toContain('https://example.test/pick')
        ->and($de)->toContain('https://example.test/tickets')
        ->and($de)->not->toContain('@if')
        ->and($en)->toContain('Please pick your seat: SXLan 2027')
        ->and($en)->toContain('You hold 2 tickets in this row')
        ->and($en)->toContain('One ticket of your registration has not been handed on yet')
        ->and($en)->not->toContain('@if')
        ->and($en)->not->toContain('@endif');

    $unpicked = [
        'recipientName' => null,
        'eventName' => 'SXLan 2027',
        'eventStartsAt' => '15.06.2027 10:00 CEST',
        'previousRowLabel' => 'Reihe 3',
        'rowLabel' => 'Reihe 5',
        'pickUrl' => 'https://example.test/pick',
    ];

    expect($render('de', 'resources.row-seat-unpicked', $unpicked))->toContain('<strong>Reihe 3</strong> nach <strong>Reihe 5</strong> verlegt')
        ->and($render('en', 'resources.row-seat-unpicked', $unpicked))->toContain('moved from <strong>Reihe 3</strong> to <strong>Reihe 5</strong>');
});

it('projects the event\'s zone, its reschedule and its cancellation for the clock', function (): void {
    $eventId = (string) Str::ulid();
    $window = seatingProjectWindow($eventId, $this->brand->id, '2027-06-15 10:00:00', '2027-06-17 18:00:00', 'Europe/Berlin');

    expect($window->timezone)->toBe('Europe/Berlin')
        ->and($window->cancelled_at)->toBeNull();

    // A reschedule carries the zone again, and may change it.
    event(new EventRescheduled(
        eventId: $eventId,
        startsAt: '2027-06-15 10:00:00',
        endsAt: '2027-06-17 18:00:00',
        timezone: 'America/New_York',
        brandId: $this->brand->id,
    ));
    event(new EventCancelled($eventId, $this->brand->id, 'organiser_cancelled', '2027-06-01T10:00:00+00:00'));

    $window->refresh();
    expect($window->timezone)->toBe('America/New_York')
        ->and($window->cancelled_at?->utc()->format('Y-m-d H:i:s'))->toBe('2027-06-01 10:00:00');
});

it('does not block check-in for a holder without a seat: the entrance does not ask Resources', function (): void {
    $scene = rowRemindScene($this->brand);
    $claim = rowRemindClaim($scene);
    $holder = ticketPerson();
    $this->travelTo(CarbonImmutable::parse('2027-06-15 08:30:00', 'UTC'));

    EntranceEventProfile::factory()
        ->policy(ReentryPolicy::Unlimited)
        ->withDays([['day_id' => (string) Str::ulid(), 'date' => '2027-06-15', 'sequence' => 1, 'label' => 'Tag 1', 'day_ends_at' => '03:00']])
        ->create(['event_id' => $scene['eventId']]);

    // The ticket is a row ticket's: its registration holds a row claim, and
    // Resources' own read model of the ticket has no seat bound to it.
    $admission = Admission::factory()->assigned($holder->id)->create(['event_id' => $scene['eventId'], 'registration_id' => $claim->registration_id]);
    $ticket = new ResourceAdmission(['id' => $admission->id, 'registration_id' => $claim->registration_id, 'event_id' => $scene['eventId'], 'holder_user_id' => $holder->id, 'buyer_user_id' => $holder->id, 'state' => ResourceAdmission::STATE_ASSIGNED]);
    $ticket->forceFill(['brand_id' => $this->brand->id])->save();

    $checkIn = app(CheckInFromConsole::class)->handle($admission, $scene['eventId'], (string) Str::ulid(), 'in');

    expect($checkIn->result)->toBe(CheckInResult::Accepted)
        ->and(UnseatedTickets::constrain(ResourceAdmission::withoutBrandScope()->where('registration_id', $claim->registration_id))->count())->toBe(1);
});
