<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Konventix\Admission\Data\EntranceOwedCheckData;
use Konventix\Admission\Data\EntranceSearchResultData;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Queries\AttendeeListQuery;
use Konventix\Admission\Support\EvaluateAdmissionValidity;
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
 * query does not wander into random ids. The reference clause applies only
 * to a fragment of at least `REFERENCE_MIN_LENGTH` (four) characters, so a
 * three-letter name search does not return random tickets, and reference
 * hits are listed before name hits. `%`, `_` and `\` match themselves.
 *
 * The query must be at least `MIN_LENGTH` characters once the handle sigil
 * is dropped, and at most `LIMIT` hits come back, ordered by name after the reference hits.
 *
 * "Inside" and the owed checks are read on the event day that covers now, as
 * the attendee list reads them. A ticket that is inside, that the core would
 * refuse, or that sits outside every event day owes nothing.
 */
final class SearchEntranceAdmissions
{
    public const int MIN_LENGTH = 3;

    public const int LIMIT = 10;

    public const int REFERENCE_MIN_LENGTH = 4;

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

    /**
     * @return Collection<int, Admission>
     */
    private function matching(string $brandId, string $eventId, string $needle, string $fragment): Collection
    {
        $pattern = '%'.AttendeeListQuery::escapeLike($needle).'%';
        // A short fragment ("max") would hit random ids; the reference clause
        // needs at least four characters.
        $useReference = mb_strlen($fragment) >= self::REFERENCE_MIN_LENGTH;
        $referencePattern = '%'.AttendeeListQuery::escapeLike($fragment).'%';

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
            ->where(function (Builder $inner) use ($pattern, $useReference, $referencePattern): void {
                $inner->where('holder.display_name', 'ilike', $pattern)
                    ->orWhere('holder.username', 'ilike', $pattern);

                if ($useReference) {
                    $inner->orWhereRaw(
                        'right(admissions.id, 8) ilike ?',
                        [$referencePattern],
                    );
                }
            })
            ->when($useReference, fn (Builder $query) => $query->orderByRaw(
                '(right(admissions.id, 8) ilike ?) desc',
                [$referencePattern],
            ))
            ->orderByRaw('holder.display_name asc nulls last')
            ->orderBy('admissions.id')
            ->limit(self::LIMIT)
            ->get();
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
