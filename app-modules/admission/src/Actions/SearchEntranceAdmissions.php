<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Konventix\Admission\Data\EntranceOwedCheckData;
use Konventix\Admission\Data\EntranceSearchResultData;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Queries\AttendeeListQuery;
use Konventix\Admission\Support\LatestAcceptedCheckIn;
use Konventix\Admission\Support\OwedChecks;
use Konventix\Admission\Support\TicketReference;

/**
 * The door's name search (entrance PWA design §5.5, D-ENT-04): a device that
 * cannot read a code asks the server, and the answer is names on a screen —
 * nothing the device may keep.
 *
 * Scope is the device's own: its brand and the event of its checkpoint, never
 * a parameter. Crew admissions are admissions like any other and are found
 * the same way. The match is one case-insensitive partial match on the
 * holder's display name and handle, plus the ticket reference as the guest
 * reads it out: `TicketReference::searchFragment()` drops the hyphen and
 * whitespace and the comparison is against the last eight characters of the
 * id — exactly what the printed reference is made of — so `ab12 cd34`,
 * `AB12-CD34` and `ab12cd34` find the same ticket and a name typed as a
 * query does not wander into random ids. `%`, `_` and `\` match themselves.
 *
 * The query must be at least `MIN_LENGTH` characters once the handle sigil
 * is dropped, and at most `LIMIT` hits come back, ordered by name.
 *
 * "Inside" and the owed checks are read on the event day that covers now, as
 * the attendee list reads them. A ticket that is inside, that the core would
 * refuse, or that sits outside every event day owes nothing.
 */
final class SearchEntranceAdmissions
{
    public const int MIN_LENGTH = 3;

    public const int LIMIT = 10;

    public function __construct(
        private readonly EvaluateAdmissionValidity $evaluateValidity,
    ) {}

    /**
     * @return list<EntranceSearchResultData>
     */
    public function handle(EntranceDevice $device, string $query): array
    {
        $term = trim($query);
        $needle = ltrim($term, '@');

        if (mb_strlen($needle) < self::MIN_LENGTH) {
            return [];
        }

        $brandId = $device->brand_id;
        $eventId = Checkpoint::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereKey($device->checkpoint_id)
            ->firstOrFail()
            ->event_id;

        $admissions = $this->matching($brandId, $eventId, $needle, TicketReference::searchFragment($term));

        if ($admissions->isEmpty()) {
            return [];
        }

        $now = now();
        $day = LatestAcceptedCheckIn::day($brandId, $eventId, $now);
        $directions = $this->directions($brandId, $admissions->pluck('id')->all(), $day->dayId);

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

    /**
     * @return Collection<int, Admission>
     */
    private function matching(string $brandId, string $eventId, string $needle, string $fragment): Collection
    {
        $pattern = '%'.AttendeeListQuery::escapeLike($needle).'%';

        return Admission::withoutBrandScope()
            ->where('admissions.brand_id', $brandId)
            ->where('admissions.event_id', $eventId)
            ->leftJoin('admission_people as holder', 'holder.id', '=', 'admissions.holder_user_id')
            ->leftJoin('admission_registration_summaries as summary', function (JoinClause $join): void {
                $join->on('summary.registration_id', '=', 'admissions.registration_id')
                    ->on('summary.brand_id', '=', 'admissions.brand_id');
            })
            ->select([
                'admissions.*',
                'holder.display_name as holder_name',
                'holder.username as holder_username',
                'summary.type_name as type_name',
            ])
            ->where(function (Builder $inner) use ($pattern, $fragment): void {
                $inner->where('holder.display_name', 'ilike', $pattern)
                    ->orWhere('holder.username', 'ilike', $pattern);

                // A fragment of fewer than three characters would match a
                // third of all tickets; the reference needs a real piece.
                if (mb_strlen($fragment) >= self::MIN_LENGTH) {
                    $inner->orWhereRaw(
                        'right(admissions.id, 8) ilike ?',
                        ['%'.AttendeeListQuery::escapeLike($fragment).'%'],
                    );
                }
            })
            ->orderByRaw('holder.display_name asc nulls last')
            ->orderBy('admissions.id')
            ->limit(self::LIMIT)
            ->get();
    }

    /**
     * The latest standing direction per admission on the day (`CheckIn::standing()`,
     * so a later change of what counts as standing lands here too).
     *
     * @param  array<int, string>  $admissionIds
     * @return array<string, string>
     */
    private function directions(string $brandId, array $admissionIds, ?string $dayId): array
    {
        $directions = [];

        $rows = CheckIn::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('admission_id', $admissionIds)
            ->standing()
            ->when($dayId !== null, fn (Builder $query) => $query->where('event_day_id', $dayId))
            ->orderBy('scanned_at')
            ->orderBy('id')
            ->get(['admission_id', 'direction']);

        // Ascending, so the last row per admission wins.
        foreach ($rows as $row) {
            $directions[$row->admission_id] = (string) $row->direction;
        }

        return $directions;
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
