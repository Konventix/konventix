<?php

declare(strict_types=1);

namespace Konventix\Admission\Doors;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Konventix\Admission\Data\EntranceOwedCheckData;
use Konventix\Admission\Data\EntranceSearchResultData;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Support\EvaluateAdmissionValidity;
use Konventix\Admission\Support\LatestAcceptedCheckIn;
use Konventix\Admission\Support\OwedChecks;
use Konventix\Admission\Support\TicketReference;

/**
 * The door search's answer (entrance PWA design §5.5), the mapping half
 * (addendum R12): the rows `Queries\EntranceAdmissionSearchQuery` found, as
 * names on a screen. "Inside" and the owed checks are read on the event day
 * that covers now, as the attendee list reads them. A ticket that is inside,
 * that the core would refuse, or that sits outside every event day owes
 * nothing.
 */
final class EntranceSearchResults
{
    public function __construct(
        private readonly EvaluateAdmissionValidity $evaluateValidity,
    ) {}

    /**
     * @param  EloquentCollection<int, Admission>  $admissions  one brand and one event, as the Query read them
     * @return list<EntranceSearchResultData>
     */
    public function of(EloquentCollection $admissions): array
    {
        $first = $admissions->first();

        if ($first === null) {
            return [];
        }

        $brandId = $first->brand_id;
        $eventId = $first->event_id;
        $now = now();
        $day = LatestAcceptedCheckIn::day($brandId, $eventId, $now);
        $directions = LatestAcceptedCheckIn::perAdmission($brandId, $eventId, $day->dayId)
            ->whereIn('check_ins.admission_id', $admissions->pluck('id')->all())
            ->pluck('direction', 'admission_id')
            ->all();

        $valid = $admissions->mapWithKeys(fn (Admission $admission): array => [
            $admission->id => $this->evaluateValidity->handle($admission, $now),
        ]);

        // Only a ticket that could be let in owes anything: valid, outside,
        // on an event day.
        $askable = $day->outsideEveryDay ? new Collection : $admissions->filter(
            fn (Admission $admission): bool => $valid[$admission->id] && ($directions[$admission->id] ?? null) !== 'in',
        )->values();

        // One grouped read of the ticket-type and the event-wide checks
        // (Task 3.2's merge, also what the console dialog asks); an
        // admission that is not askable is simply not a key of the result.
        $owedByAdmission = OwedChecks::forMany($askable, $day->dayId);

        return array_values($admissions->map(function (Admission $admission) use ($valid, $directions, $owedByAdmission): EntranceSearchResultData {
            $owed = [];

            foreach ($owedByAdmission[$admission->id] ?? [] as $check) {
                $owed[] = new EntranceOwedCheckData($check['key'], $check['label'], $check['documentHint'], $check['source']);
            }

            $typeName = $admission->getAttribute('type_name');

            return new EntranceSearchResultData(
                admissionId: $admission->id,
                displayName: $this->nullableString($admission->getAttribute('holder_name')),
                handle: $this->nullableString($admission->getAttribute('holder_username')),
                ticketReference: TicketReference::of($admission->id),
                typeLabel: is_string($typeName) && $typeName !== '' ? $typeName : $admission->role,
                state: $valid[$admission->id] ? 'valid' : 'revoked',
                inside: ($directions[$admission->id] ?? null) === 'in',
                owedChecks: $owed,
            );
        })->all());
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
