<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Konventix\Admission\Concerns\NarrowsToEntranceDevice;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Support\TicketReference;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The door's name search (entrance PWA design §5.5, D-ENT-04), the matching
 * half (addendum R12): a device that cannot read a code asks the server, and
 * the answer is names on a screen — nothing the device may keep.
 * `Doors\EntranceSearchResults` maps the rows.
 *
 * Arguments: `[0]` the `EntranceDevice`, `[1]` the term as typed. Scope is
 * the device's own: its brand and the event of its checkpoint, never a
 * parameter. Crew admissions are admissions like any other and are found the
 * same way. The match is one case-insensitive partial match on the holder's
 * display name and handle, plus the ticket reference as the guest reads it
 * out: `TicketReference::searchFragment()` drops the hyphen and whitespace
 * and the comparison is against the last eight characters of the id —
 * exactly what the printed reference is made of — so `ab12 cd34`,
 * `AB12-CD34` and `ab12cd34` find the same ticket and a name typed as a
 * query does not wander into random ids. The reference clause applies only
 * to a fragment of at least `REFERENCE_MIN_LENGTH` (four) characters, so a
 * three-letter name search does not return random tickets, and reference
 * hits are listed before name hits. `%`, `_` and `\` match themselves.
 *
 * A term shorter than `MIN_LENGTH` once the handle sigil is dropped reads
 * nothing; at most `LIMIT` rows come back, ordered by name after the
 * reference hits. For the entrance-device actor only.
 *
 * @implements Query<Admission>
 */
final class EntranceAdmissionSearchQuery implements Query
{
    use NarrowsToEntranceDevice;

    public const int MIN_LENGTH = 3;

    public const int LIMIT = 10;

    public const int REFERENCE_MIN_LENGTH = 4;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var EntranceDevice $device */
        $device = $arguments[0];
        $term = trim((string) ($arguments[1] ?? ''));
        $needle = ltrim($term, '@');

        if (! $this->isEntranceDevice($actor) || mb_strlen($needle) < self::MIN_LENGTH) {
            return Admission::withoutBrandScope()->whereRaw('1 = 0');
        }

        $fragment = TicketReference::searchFragment($term);
        $pattern = '%'.AttendeeListQuery::escapeLike($needle).'%';
        // A short fragment ("max") would hit random ids; the reference clause
        // needs at least four characters.
        $useReference = mb_strlen($fragment) >= self::REFERENCE_MIN_LENGTH;
        $referencePattern = '%'.AttendeeListQuery::escapeLike($fragment).'%';

        return Admission::withoutBrandScope()
            ->where('admissions.brand_id', $device->brand_id)
            ->whereIn('admissions.event_id', $this->eventOfDevice($device))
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
            ->limit(self::LIMIT);
    }
}
