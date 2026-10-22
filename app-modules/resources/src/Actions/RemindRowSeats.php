<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\RowReminderStage;
use Konventix\Resources\Events\RowSeatReminderSent;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\ResourceRowReminder;
use Konventix\Resources\Models\SeatRow;
use Konventix\Resources\Support\RowReminderClock;
use Konventix\Resources\Support\RowReminderRecipient;
use Konventix\Resources\Support\RowReminderRecipients;
use Konventix\Resources\Support\RowSeatMails;
use Throwable;

/**
 * The row-seat reminders (#614, D-RES-13, design §8): on the morning seven days
 * and again one day before the event, at 09:00 on its own clock, everybody who
 * has to pick a seat in a row ticket's row is reminded with
 * `resources.row-seat-reminder` — each **holder of a ticket without a seat**
 * (a link to their picker) and the **buyer** while tickets have no holder ("N
 * tickets are not handed on yet; everybody picks their own seat"); somebody who
 * is both gets one mail with both parts. Row tickets only: single tickets pick
 * after confirmation as they always did, and nobody is reminded about them.
 * No seat is assigned and check-in is never blocked — the mail only asks.
 *
 * **Which events.** Those the window projection (`resource_event_windows`)
 * says have not started, are not cancelled or archived and know their zone;
 * `RowReminderClock` decides the stage per event — of the two mornings the
 * latest one already past, never after the start — and the sweep narrows in
 * SQL to a superset first.
 *
 * **Which claims and people.** Row claims holding a row (`placed`, a
 * `seat_row_id`) of a brand that has Resources on; the tickets that exist only
 * for a confirmed registration (an unpaid transfer has none and gets no
 * reminder, a cancelled registration's claim is `released`); and
 * `RowReminderRecipients` for the rest.
 *
 * **Exactly once per claim, person and stage.** The receipt
 * (`resource_row_reminders`, unique `(claim_id, user_id, stage)`) is written
 * under the claim's row lock **before** the mail is queued, with the recipients
 * recomputed under that lock, so two overlapping runs cannot both send. A send
 * that *threw* gives the receipt back and the next tick tries again; one that
 * was refused (no address) keeps it — a reminder is a courtesy and must not be
 * retried into a loop.
 *
 * An inner Action (ADR-0015 step 4): the scheduler's `resources:remind-row-seats`
 * dispatches it as the system actor of that name; no person may.
 */
final class RemindRowSeats implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    /**
     * The widest an event's start can be from `now` while its first reminder is
     * due: the morning seven calendar days before the day it starts on is up to
     * 7 days and 15 hours before an event at the end of its day, and a clock
     * change in between adds an hour to that; a superset on purpose, the clock
     * decides.
     */
    private const int LEAD_HOURS = (7 * 24) + 17;

    public function __construct(
        private readonly RowReminderRecipients $recipients,
        private readonly RowSeatMails $mails,
    ) {}

    /**
     * @return int how many reminders were handed to Messaging
     */
    public function handle(?CarbonInterface $now = null): int
    {
        $now ??= now();
        $sent = 0;

        foreach ($this->dueWindows($now) as [$window, $stage]) {
            if (! app(ModuleGate::class)->isActiveForBrand('resources', $window->brand_id)) {
                continue;
            }

            $dueAt = RowReminderClock::dueAt($window->starts_at, (string) $window->timezone, $stage);

            foreach ($this->candidateClaims($window) as $claim) {
                $sent += $this->remind($claim, $window, $stage, $dueAt);
            }
        }

        return $sent;
    }

    /**
     * @return iterable<array{0: ResourceEventWindow, 1: RowReminderStage}>
     */
    private function dueWindows(CarbonInterface $now): iterable
    {
        $instant = $now->copy()->utc();

        // `starts_at` is a UTC instant: only events that have not started and
        // whose first morning could have come qualify; the clock decides which.
        foreach (ResourceEventWindow::withoutBrandScope()
            ->whereNull('cancelled_at')
            ->whereNull('archived_at')
            ->whereNotNull('timezone')
            ->where('starts_at', '>', $instant->format('Y-m-d H:i:s'))
            ->where('starts_at', '<=', $instant->copy()->addHours(self::LEAD_HOURS)->format('Y-m-d H:i:s'))
            ->orderBy('id')
            ->lazyById() as $window) {
            $stage = RowReminderClock::activeStage($window->starts_at, (string) $window->timezone, $now);

            if ($stage !== null) {
                yield [$window, $stage];
            }
        }
    }

    /**
     * The event's row claims that hold a row — a superset of those with
     * somebody to remind; `remind()` asks the recipients per claim.
     *
     * @return iterable<ResourceClaim>
     */
    private function candidateClaims(ResourceEventWindow $window): iterable
    {
        return ResourceClaim::withoutBrandScope()
            ->where('brand_id', $window->brand_id)
            ->where('event_id', $window->event_id)
            ->rowClaims()
            ->where('state', ClaimState::Placed->value)
            ->whereNotNull('seat_row_id')
            ->lazyById();
    }

    private function remind(ResourceClaim $candidate, ResourceEventWindow $window, RowReminderStage $stage, CarbonImmutable $dueAt): int
    {
        // The cheap read first, without a lock: most claims have nobody left to
        // remind on most ticks.
        if ($this->recipients->for($candidate, $stage, $dueAt) === []) {
            return 0;
        }

        /** @var array{claim: ResourceClaim, row: string, receipts: array<string, ResourceRowReminder>, to: array<string, RowReminderRecipient>}|null $due */
        $due = DB::transaction(function () use ($candidate, $stage, $dueAt): ?array {
            $claim = ResourceClaim::withoutBrandScope()->whereKey($candidate->getKey())->lockForUpdate()->first();

            if ($claim === null || $claim->state !== ClaimState::Placed || $claim->seat_row_id === null) {
                return null;
            }

            // Recomputed under the lock: a run that finished while this one waited
            // has written its receipts, and they are left out.
            $to = $this->recipients->for($claim, $stage, $dueAt);

            if ($to === []) {
                return null;
            }

            $receipts = [];

            foreach ($to as $userId => $recipient) {
                $receipt = new ResourceRowReminder([
                    'claim_id' => $claim->id,
                    'user_id' => $recipient->userId,
                    'stage' => $stage->value,
                    'sent_at' => now(),
                ]);
                // brand_id from the claim, not ambient context (ADR-0010).
                $receipt->forceFill(['brand_id' => $claim->brand_id])->save();
                $receipts[$userId] = $receipt;
            }

            $row = SeatRow::withoutBrandScope()->withTrashed()->whereKey($claim->seat_row_id)->value('label');

            return ['claim' => $claim, 'row' => is_string($row) ? $row : '', 'receipts' => $receipts, 'to' => $to];
        });

        if ($due === null) {
            return 0;
        }

        $sent = 0;

        foreach ($due['to'] as $userId => $recipient) {
            if ($this->send($due['claim'], $window, $due['row'], $recipient, $stage, $due['receipts'][$userId])) {
                $sent++;
            }
        }

        return $sent;
    }

    private function send(ResourceClaim $claim, ResourceEventWindow $window, string $rowLabel, RowReminderRecipient $recipient, RowReminderStage $stage, ResourceRowReminder $receipt): bool
    {
        try {
            $sent = $this->mails->sendReminder($claim, $window, $rowLabel, $recipient, $stage);

            event(new RowSeatReminderSent($claim->brand_id, $claim->id, $stage->value, $sent ? RowSeatReminderSent::SENT : RowSeatReminderSent::REFUSED));

            return $sent;
        } catch (Throwable $exception) {
            // A mail that threw is a mail that did not go: give the receipt
            // back so the next tick tries again, and report it.
            ResourceRowReminder::withoutBrandScope()->whereKey($receipt->getKey())->delete();

            Log::error('Row seat reminder failed; it will be tried again.', [
                'claim_id' => $claim->id,
                'stage' => $stage->value,
                'reason' => $exception->getMessage(),
            ]);
            report($exception);

            event(new RowSeatReminderSent($claim->brand_id, $claim->id, $stage->value, RowSeatReminderSent::FAILED));

            return false;
        }
    }
}
