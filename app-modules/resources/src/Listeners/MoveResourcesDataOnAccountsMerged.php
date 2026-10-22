<?php

declare(strict_types=1);

namespace Konventix\Resources\Listeners;

use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceCompetitionEntrant;
use Konventix\Resources\Support\PublicSeatNames;

/**
 * #285 (spec B8): seat claims (who may pick), Resources' copy of the
 * person's tickets (held and bought — Admission moves its own rows on the
 * same event, so the copy is moved here rather than waiting for a
 * re-announcement) and places an operator reserved under their own
 * account (`holder_type = 'operator'`) follow an account merge. A booking
 * held by a registration names the registration and moves with it; a
 * plan's `created_by` is authorship and stays. No unique index involves
 * these columns. Ungated, inside the merge transaction. Writes this
 * module's own tables directly, like a projection listener (ledger R8-D6).
 *
 * The seat overlay's rosters (F3d, `resource_competition_entrants`) follow
 * too: Competition moves its own memberships on the same event and
 * announces nothing, so the merged-away id is replaced in every member list
 * here — once, if both accounts were on the same roster.
 *
 * And the public seat plan's names (ADR-0089): the places now belong to the
 * surviving account, whose consent alone decides whether they are named, so
 * the merged-away account is tombstoned (`PublicSeatNames::forget()`: a closed
 * account is never named again) and the cached answers of every event either
 * account sat in are dropped after the commit, found before the rows move.
 */
final class MoveResourcesDataOnAccountsMerged
{
    private const string MODULE = 'resources';

    public function handle(AccountsMerged $event): void
    {
        $report = app(AccountMergeReport::class);
        $from = $event->mergedUserId;
        $to = $event->survivingUserId;

        $names = app(PublicSeatNames::class);
        $names->forgetEventsOf($to);
        $names->forget($from);

        $report->record(self::MODULE, 'Seat claims', ResourceClaim::withoutBrandScope()->where('registrant_user_id', $from)->update(['registrant_user_id' => $to]));
        $report->record(self::MODULE, 'Seating tickets held', ResourceAdmission::withoutBrandScope()->where('holder_user_id', $from)->update(['holder_user_id' => $to]));
        $report->record(self::MODULE, 'Seating tickets bought', ResourceAdmission::withoutBrandScope()->where('buyer_user_id', $from)->update(['buyer_user_id' => $to]));
        $report->record(self::MODULE, 'Places reserved by the person', ResourceBooking::withoutBrandScope()
            ->where('holder_type', ResourceBooking::HOLDER_OPERATOR)
            ->where('holder_id', $from)
            ->update(['holder_id' => $to]));

        $entries = ResourceCompetitionEntrant::withoutBrandScope()->whereJsonContains('member_user_ids', $from)->get();

        foreach ($entries as $entrant) {
            $entrant->forceFill([
                'member_user_ids' => array_values(array_unique(array_map(
                    static fn (string $userId): string => $userId === $from ? $to : $userId,
                    $entrant->member_user_ids,
                ))),
            ])->save();
        }

        $report->record(self::MODULE, 'Tournament rosters (seat plan)', $entries->count());
    }
}
