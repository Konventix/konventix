<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Carbon\CarbonInterface;
use Konventix\Resources\Enums\RowReminderStage;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceRowReminder;

/**
 * Whom a row ticket's reminder of one stage still goes to (#614, D-RES-13,
 * design §8): every **holder** of a ticket without a seat in the row, and the
 * **buyer** while tickets have no holder; somebody who is both is one recipient
 * with both parts. People who already have the stage's receipt are left out —
 * this is also what makes the sweep idempotent.
 *
 * Only tickets that were in their current state **before the stage's
 * morning** count (`resource_admissions.updated_at` up to `$dueAt`): a ticket
 * handed out, or a registration confirmed, after that morning is not reminded
 * about at once, the next stage reaches it. A ticket that is not unseated is
 * `UnseatedTickets`' definition. A ticket whose holder is the buyer is the
 * holder's, not "not handed out".
 *
 * A reader, no capability of its own: the sweep that calls it is a system
 * Action. Runs without a brand in context, so every read escapes the scope.
 */
final class RowReminderRecipients
{
    /**
     * @return array<string, RowReminderRecipient> by user id, in ticket order
     */
    public function for(ResourceClaim $claim, RowReminderStage $stage, CarbonInterface $dueAt): array
    {
        $tickets = UnseatedTickets::constrain(ResourceAdmission::withoutBrandScope()
            ->where('resource_admissions.brand_id', $claim->brand_id)
            ->where('resource_admissions.registration_id', $claim->registration_id)
            // `updated_at` is a UTC timestamp; a bound Carbon is written as its own wall clock.
            ->where('resource_admissions.updated_at', '<=', $dueAt->copy()->utc()->format('Y-m-d H:i:s')))
            ->orderBy('resource_admissions.id')
            ->get();

        if ($tickets->isEmpty()) {
            return [];
        }

        /** @var array<string, list<string>> $held */
        $held = [];
        /** @var array<string, int> $unassigned */
        $unassigned = [];

        foreach ($tickets as $ticket) {
            if ($ticket->holder_user_id !== null) {
                $held[$ticket->holder_user_id][] = $ticket->id;
            } elseif ($ticket->buyer_user_id !== null) {
                $unassigned[$ticket->buyer_user_id] = ($unassigned[$ticket->buyer_user_id] ?? 0) + 1;
            }
        }

        $reminded = ResourceRowReminder::withoutBrandScope()
            ->where('claim_id', $claim->id)
            ->where('stage', $stage->value)
            ->pluck('user_id')
            ->flip();

        $recipients = [];

        foreach (array_unique([...array_keys($held), ...array_keys($unassigned)]) as $key) {
            $userId = (string) $key;

            if ($reminded->has($userId)) {
                continue;
            }

            $recipients[$userId] = new RowReminderRecipient($userId, $held[$userId] ?? [], $unassigned[$userId] ?? 0);
        }

        return $recipients;
    }
}
