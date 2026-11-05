<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Sponsoring\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Sponsoring\Enums\Permission;
use Konventix\Sponsoring\Events\SponsoringActionRecorded;
use Konventix\Sponsoring\Models\CompetitionSponsor;
use Konventix\Sponsoring\Models\CompetitionSummary;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * Replaces one competition's sponsor selection with `$sponsorIds`, in that
 * order (competition sponsors and prizes design D-CSP-01) — `SyncEventSponsors`
 * for a competition, under the same capability (D-CSP-06).
 *
 * Every id must be a sponsor of the competition's own brand (the brand comes
 * from Sponsoring's competition summary, never from the request) and appear
 * once; a refusal leaves the previous selection as it was. The summary row
 * is locked first so two saves take turns, and the chosen sponsors are
 * locked for the write so a `DeleteSponsor` at the same moment either sees
 * the selection or finds the id gone.
 *
 * The `sponsoring.competition-sponsors-saved` audit entry follows the commit (#664), with the
 * chosen ids in order; a dry run of the token API discards it.
 */
final class SyncCompetitionSponsors implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::SelectEventSponsors;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    /**
     * @param  list<string>  $sponsorIds
     */
    public function handle(CompetitionSummary $summary, array $sponsorIds): void
    {
        if (count($sponsorIds) !== count(array_unique($sponsorIds))) {
            throw ValidationException::withMessages(['sponsorIds' => __('A sponsor can be chosen only once.')]);
        }

        DB::transaction(function () use ($summary, $sponsorIds): void {
            CompetitionSummary::withoutBrandScope()->whereKey($summary->getKey())->lockForUpdate()->first();

            $known = $sponsorIds === [] ? [] : Sponsor::withoutBrandScope()
                ->forBrand($summary->brand_id)
                ->whereKey($sponsorIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->all();

            if (count($known) !== count($sponsorIds)) {
                throw ValidationException::withMessages(['sponsorIds' => __('Pick sponsors of this competition’s brand.')]);
            }

            CompetitionSponsor::withoutBrandScope()
                ->forBrand($summary->brand_id)
                ->where('competition_id', $summary->competition_id)
                ->delete();

            $position = 0;

            foreach ($sponsorIds as $sponsorId) {
                $row = new CompetitionSponsor([
                    'competition_id' => $summary->competition_id,
                    'sponsor_id' => $sponsorId,
                    'position' => $position++,
                ]);
                $row->brand_id = $summary->brand_id;
                $row->save();
            }

            AfterCommit::dispatch(new SponsoringActionRecorded('sponsoring.competition-sponsors-saved', $summary->competition_id, $summary->brand_id, ['sponsor_ids' => implode(',', $sponsorIds)]));
        });
    }
}
