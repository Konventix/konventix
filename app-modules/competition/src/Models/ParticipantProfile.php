<?php

declare(strict_types=1);

namespace Konventix\Competition\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Competition's read model of who a person is (design §10).
 *
 * **Every page in this module renders names from here, never from Identity.**
 * Identity owns accounts and this module may not import its `User` (ADR-0004,
 * ADR-0014); the profile of record travels on `UserProfileUpdated`
 * (ADR-0051 §6) and `Listeners\ProjectParticipantProfile` writes it here.
 * An architecture test asserts the import never appears.
 *
 * Deliberately NOT `BelongsToBrand` — accounts are operator-global
 * (ADR-0016), so one display name would otherwise need a row per brand — and
 * NOT `HasUlids`: the key is the user's own ULID, assigned from the payload
 * and never generated. No factory either; rows exist only through the
 * projection, so a test emits the Identity event instead.
 *
 * **A row is never deleted** (#336). `anonymized_at` set makes it a
 * tombstone: the person was erased, and `isErased()` is the one question
 * every writer that would otherwise touch this id — the two other
 * projections here, and Registration's and Admission's — asks before
 * writing it again. `Listeners\ForgetAnonymizedParticipant` and
 * `Gdpr\CompetitionGdprHandler::delete()` are the only two places that set
 * it, through the shared `Gdpr\ForgetPerson::forever()`.
 *
 * @property string $user_id
 * @property string $display_name
 * @property string|null $username
 * @property string $visibility
 * @property Carbon|null $anonymized_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ParticipantProfile extends Model
{
    protected $table = 'competition_participant_profiles';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['user_id', 'display_name', 'username', 'visibility', 'anonymized_at'];

    /**
     * Whether this id belongs to a tombstoned person (#336) — a single
     * query, asked by every writer of a `user_id`/`holder_user_id` in this
     * module before it writes one, so an erasure survives every replay of
     * `RegistrationStandingAnnounced` and `AdmissionOwnershipAnnounced` that
     * comes after it.
     */
    public static function isErased(string $userId): bool
    {
        return self::query()->whereKey($userId)->whereNotNull('anonymized_at')->exists();
    }

    /**
     * Display names for a set of user ids, keyed by id. A user with no row
     * yet — registered before this projection existed, or still travelling
     * through the queue — falls back to a dash rather than to their ULID: an
     * id on a public page is noise at best and a handle to probe at worst.
     *
     * @param  list<string>  $userIds
     * @return array<string, string>
     */
    public static function displayNamesFor(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        /** @var array<string, string> $names */
        $names = self::query()
            ->whereIn('user_id', array_values(array_unique($userIds)))
            ->pluck('display_name', 'user_id')
            ->all();

        $resolved = [];

        foreach ($userIds as $userId) {
            $resolved[$userId] = $names[$userId] ?? '—';
        }

        return $resolved;
    }

    /**
     * Handles (`username`) for a set of user ids, keyed by id — the only
     * name a participant or public page may print (ADR-0065). A person with
     * no row yet, a row projected before the column existed, or a tombstone
     * (#336, which clears the handle) maps to null; the caller prints a
     * neutral placeholder, never `display_name`, the e-mail or the ULID.
     *
     * @param  list<string>  $userIds
     * @return array<string, string|null>
     */
    public static function usernamesFor(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        /** @var array<string, string|null> $usernames */
        $usernames = self::query()
            ->whereIn('user_id', array_values(array_unique($userIds)))
            ->whereNull('anonymized_at')
            ->pluck('username', 'user_id')
            ->all();

        $resolved = [];

        foreach ($userIds as $userId) {
            $username = $usernames[$userId] ?? null;
            $resolved[$userId] = is_string($username) && $username !== '' ? $username : null;
        }

        return $resolved;
    }

    /**
     * `usernamesFor()` as one printable word each, for a sentence a
     * participant reads (a refusal naming the teammates who are still
     * missing): `@mia`, or the neutral "Player" for somebody with no handle.
     * Never the display name — that is the desk's sentence, built from
     * `displayNamesFor()` (ADR-0065).
     *
     * @param  list<string>  $userIds
     * @return array<string, string>
     */
    public static function handleLabelsFor(array $userIds): array
    {
        return array_map(
            static fn (?string $username): string => $username === null ? __('Player') : '@'.$username,
            self::usernamesFor($userIds),
        );
    }

    /**
     * The console's person search (design §5.2): people the §5.1 gate lets
     * into this event's competitions — a non-revoked admission in their own
     * name, crew included (D-CMP-40) — whose name or username contains
     * `$term`, at most `$limit` of them, by name.
     *
     * Only somebody who could actually be added is offered: `AddTeamMember`
     * refuses anybody else, and a search that listed them would be a list of
     * refusals.
     *
     * `$alsoUserIds` are people the caller already matched by something
     * Competition does not hold, such as the account e-mail (#486); the
     * eligibility filter still applies to them.
     *
     * @param  list<string>  $alsoUserIds
     * @return Collection<int, self>
     */
    public static function searchEligible(string $brandId, string $eventId, string $term, int $limit = 10, array $alsoUserIds = []): Collection
    {
        $pattern = '%'.addcslashes($term, '%_\\').'%';

        return self::query()
            // A tombstone (#336) is never offered: the person was erased,
            // and `AddTeamMember` would refuse them anyway once it looked
            // them up — this just keeps the desk from seeing the name at
            // all.
            ->whereNull('anonymized_at')
            ->whereIn('user_id', AdmissionPresence::holderIdsQuery($brandId, $eventId))
            ->where(fn ($query) => $query
                ->where('display_name', 'ilike', $pattern)
                ->orWhere('username', 'ilike', $pattern)
                ->when($alsoUserIds !== [], fn ($query) => $query->orWhereIn('user_id', $alsoUserIds)))
            ->orderBy('display_name')
            ->limit($limit)
            ->get();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['anonymized_at' => 'datetime'];
    }
}
