<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Illuminate\Database\Eloquent\Collection;
use Konventix\Admission\Data\MyTicketData;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Models\Person;

/**
 * The "My tickets" page props (design §4.1, §7, #292 §4.5) for rows the
 * person's own Queries found (`HeldAdmissionsQuery`,
 * `ManagedAdmissionsQuery`). Events are named and linked from this module's
 * own summary; holders are handles (ADR-0065). Two reads for the whole page,
 * never one per ticket.
 */
final class BuildMyTickets
{
    /**
     * @param  Collection<int, Admission>  $held
     * @param  Collection<int, Admission>  $managed
     * @return array{tickets: array<int, array<string, mixed>>, managed: array<int, array<string, mixed>>}
     */
    public function build(Collection $held, Collection $managed): array
    {
        $events = EventSummary::query()
            ->whereIn('event_id', $held->pluck('event_id')->merge($managed->pluck('event_id'))->unique())
            ->get()
            ->keyBy('event_id');

        $holderUsernames = Person::query()
            ->whereIn('id', $managed->pluck('holder_user_id')->filter()->unique())
            ->pluck('username', 'id');

        return [
            'tickets' => $held
                ->map(fn (Admission $admission): array => MyTicketData::ofModel(
                    $admission,
                    $events->get($admission->event_id)?->name,
                    $events->get($admission->event_id)?->slug,
                )->toArray())
                ->all(),
            'managed' => $managed
                ->map(fn (Admission $admission): array => MyTicketData::ofModel(
                    $admission,
                    $events->get($admission->event_id)?->name,
                    $events->get($admission->event_id)?->slug,
                    $admission->holder_user_id === null ? null : $holderUsernames->get($admission->holder_user_id),
                )->toArray())
                ->all(),
        ];
    }
}
