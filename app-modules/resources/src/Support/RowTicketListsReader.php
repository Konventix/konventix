<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Konventix\Platform\Brands\BrandTimezones;
use Konventix\Platform\Users\UserDirectory;
use Konventix\Resources\Data\PendingRowTicketData;
use Konventix\Resources\Data\UnpickedRowHolderData;
use Konventix\Resources\Enums\RowAwaiting;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceRowReminder;
use Konventix\Resources\Models\SeatRow;

/**
 * The two row-ticket lists on the seat assignment page (#614, design §8) from
 * the rows their Queries proved: the names, the last reminder, the links and
 * the computed "overdue". A reader over rows already authorised
 * (`UnpickedRowHoldersQuery`, `PendingRowTicketsQuery`, both `view-resources`);
 * it carries no capability of its own, like `SeatAssignmentReader`. Runs on the
 * admin host, so every read escapes `BrandScope` (ADR-0029). A bounded number
 * of queries whatever the number of rows.
 *
 * What it links to is the caller's decision: `$registrationUrl` /
 * `$transfersUrl` / `$doorUrl` are closures only when the viewer may open the
 * target (`registration.view-registrations`, `commerce.view-orders`,
 * `commerce.book-manual-payment`), so a list never offers a link that answers
 * 403.
 */
final class RowTicketListsReader
{
    public function __construct(
        private readonly UserDirectory $directory,
        private readonly BrandTimezones $timezones,
    ) {}

    /**
     * @param  Collection<int, ResourceAdmission>  $tickets  rows of `UnpickedRowHoldersQuery`
     * @param  list<string>  $brandIds
     * @param  (callable(string): string)|null  $registrationUrl  registration id => URL; null when the viewer may not open registrations
     * @return list<UnpickedRowHolderData>
     */
    public function unpicked(Collection $tickets, array $brandIds, ?callable $registrationUrl): array
    {
        if ($tickets->isEmpty()) {
            return [];
        }

        $names = $this->directory->namesFor(
            array_values(array_unique(array_filter([
                ...$tickets->pluck('holder_user_id')->all(),
                ...$tickets->pluck('buyer_user_id')->all(),
            ]))),
            $brandIds,
        );

        // The last reminder of each person on each claim, any stage: one query.
        /** @var Collection<string, string> $reminded claim:user => the latest sent_at */
        $reminded = ResourceRowReminder::withoutBrandScope()
            ->whereIn('claim_id', $tickets->pluck('claim_id')->unique()->all())
            ->selectRaw('claim_id, user_id, max(sent_at) as last_sent_at')
            ->groupBy('claim_id', 'user_id')
            ->get()
            ->mapWithKeys(static fn (ResourceRowReminder $receipt): array => [
                $receipt->claim_id.':'.$receipt->user_id => (string) $receipt->getAttribute('last_sent_at'),
            ]);

        return array_values($tickets->map(function (ResourceAdmission $ticket) use ($names, $reminded, $registrationUrl): UnpickedRowHolderData {
            $claimId = (string) $ticket->getAttribute('claim_id');
            // The person who was asked: the holder, else the buyer who has to hand it on.
            $asked = $ticket->holder_user_id ?? $ticket->buyer_user_id;
            $last = $asked === null ? null : $reminded->get($claimId.':'.$asked);

            return new UnpickedRowHolderData(
                admissionId: $ticket->id,
                claimId: $claimId,
                rowId: (string) $ticket->getAttribute('row_id'),
                rowLabel: (string) $ticket->getAttribute('row_label'),
                groupName: $ticket->getAttribute('group_name'),
                holderName: $ticket->holder_user_id === null ? null : $this->nameOf($names, $ticket->holder_user_id),
                holderUsername: $ticket->holder_user_id === null ? null : ($names[$ticket->holder_user_id]['username'] ?? null),
                buyerName: $ticket->buyer_user_id === null ? null : $this->nameOf($names, $ticket->buyer_user_id),
                buyerUsername: $ticket->buyer_user_id === null ? null : ($names[$ticket->buyer_user_id]['username'] ?? null),
                registrationUrl: $registrationUrl !== null && $ticket->registration_id !== null ? $registrationUrl($ticket->registration_id) : null,
                lastReminderAt: $last === null ? null : CarbonImmutable::parse($last, 'UTC')->toIso8601String(),
            );
        })->all());
    }

    /**
     * Overdue transfers first, then oldest first.
     *
     * @param  Collection<int, ResourceClaim>  $claims  rows of `PendingRowTicketsQuery`
     * @param  list<string>  $brandIds
     * @param  (callable(string): string)|null  $registrationUrl  registration id => URL
     * @param  (callable(ResourceClaim): string)|null  $transfersUrl  the orders awaiting settlement of the claim's event, narrowed to transfers
     * @param  (callable(ResourceClaim): string)|null  $doorUrl  the event's door desk
     * @return list<PendingRowTicketData>
     */
    public function pending(Collection $claims, array $brandIds, ?callable $registrationUrl, ?callable $transfersUrl, ?callable $doorUrl): array
    {
        if ($claims->isEmpty()) {
            return [];
        }

        $names = $this->directory->namesFor(
            array_values(array_unique(array_filter($claims->pluck('registrant_user_id')->all()))),
            $brandIds,
        );

        $rows = SeatRow::withoutBrandScope()->withTrashed()
            ->whereIn('id', $claims->pluck('seat_row_id')->filter()->unique()->all())
            ->pluck('label', 'id');

        $today = [];

        $data = $claims->map(function (ResourceClaim $claim) use ($names, $rows, &$today, $registrationUrl, $transfersUrl, $doorUrl): PendingRowTicketData {
            $awaiting = $claim->awaiting ?? RowAwaiting::Approval;
            $today[$claim->brand_id] ??= CarbonImmutable::now($this->timezones->for($claim->brand_id))->toDateString();
            $dueOn = $awaiting === RowAwaiting::BankTransfer ? $claim->settlement_due_on?->toDateString() : null;

            return new PendingRowTicketData(
                claimId: $claim->id,
                rowLabel: $claim->seat_row_id === null ? null : ($rows[$claim->seat_row_id] ?? null),
                seats: $claim->quantity,
                groupName: $claim->group_name,
                buyerName: $claim->registrant_user_id === null ? null : $this->nameOf($names, $claim->registrant_user_id),
                buyerUsername: $claim->registrant_user_id === null ? null : ($names[$claim->registrant_user_id]['username'] ?? null),
                awaiting: $awaiting,
                dueOn: $dueOn,
                overdue: $dueOn !== null && $dueOn < $today[$claim->brand_id],
                since: ($claim->awaiting_since ?? $claim->created_at ?? CarbonImmutable::now())->toIso8601String(),
                registrationUrl: $registrationUrl === null ? null : $registrationUrl($claim->registration_id),
                listUrl: match ($awaiting) {
                    RowAwaiting::BankTransfer => $transfersUrl === null ? null : $transfersUrl($claim),
                    RowAwaiting::OnSite => $doorUrl === null ? null : $doorUrl($claim),
                    default => null,
                },
            );
        });

        return array_values($data
            ->sortBy([
                static fn (PendingRowTicketData $a, PendingRowTicketData $b): int => (int) $b->overdue <=> (int) $a->overdue,
                static fn (PendingRowTicketData $a, PendingRowTicketData $b): int => $a->since <=> $b->since,
            ])
            ->all());
    }

    /**
     * @param  array<string, array{name: string, email: string, username: string}>  $names
     */
    private function nameOf(array $names, string $userId): string
    {
        return $names[$userId]['name'] ?? substr($userId, -8);
    }
}
