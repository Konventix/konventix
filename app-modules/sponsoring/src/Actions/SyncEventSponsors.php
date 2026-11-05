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
use Konventix\Platform\Caching\BrandCache;
use Konventix\Sponsoring\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Sponsoring\Enums\Permission;
use Konventix\Sponsoring\Events\SponsoringActionRecorded;
use Konventix\Sponsoring\Models\EventSponsor;
use Konventix\Sponsoring\Models\EventSummary;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * Replaces one event's sponsor selection with `$sponsorIds`, in that order
 * (event sponsors design D-SPO-03) — one save for choice and order, the way
 * the console page submits it.
 *
 * Every id must be a sponsor of the event's own brand (the brand comes from
 * Sponsoring's event summary, never from the request) and appear once; a
 * refusal leaves the previous selection as it was. The chosen sponsors are
 * locked for the length of the write, so a `DeleteSponsor` running at the
 * same moment waits and then sees the selection, so `event_sponsors`' cascade
 * can never remove it unseen. The event's summary row is locked first, so two
 * saves of one event take turns instead of merging their rows.
 *
 * The `sponsoring.event-sponsors-saved` audit entry follows the commit (#664), with the
 * chosen ids in order; a dry run of the token API discards it.
 */
final class SyncEventSponsors implements AuthorizesRows, AuthorizingAction, DryRunSafe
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
    public function handle(EventSummary $summary, array $sponsorIds): void
    {
        if (count($sponsorIds) !== count(array_unique($sponsorIds))) {
            throw ValidationException::withMessages(['sponsorIds' => __('A sponsor can be chosen only once.')]);
        }

        DB::transaction(function () use ($summary, $sponsorIds): void {
            // Serialises saves of this event, empty selections included; the sponsor locks below only cover overlapping sets.
            EventSummary::withoutBrandScope()->whereKey($summary->getKey())->lockForUpdate()->first();

            // Locks the rows; FOR UPDATE cannot ride on an aggregate, so the ids are plucked and counted here.
            $known = $sponsorIds === [] ? [] : Sponsor::withoutBrandScope()
                ->forBrand($summary->brand_id)
                ->whereKey($sponsorIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->all();

            if (count($known) !== count($sponsorIds)) {
                throw ValidationException::withMessages(['sponsorIds' => __('Pick sponsors of this event’s brand.')]);
            }

            EventSponsor::withoutBrandScope()
                ->forBrand($summary->brand_id)
                ->where('event_id', $summary->event_id)
                ->delete();

            // The wholesale delete fires no model event: an emptied
            // selection must still move the event page's cached wall.
            app(BrandCache::class)->bumpScopeAfterCommit($summary->brand_id, 'event:'.$summary->event_id);

            $position = 0;

            foreach ($sponsorIds as $sponsorId) {
                $row = new EventSponsor([
                    'event_id' => $summary->event_id,
                    'sponsor_id' => $sponsorId,
                    'position' => $position++,
                ]);
                $row->brand_id = $summary->brand_id;
                $row->save();
            }

            AfterCommit::dispatch(new SponsoringActionRecorded('sponsoring.event-sponsors-saved', $summary->event_id, $summary->brand_id, ['sponsor_ids' => implode(',', $sponsorIds)]));
        });
    }
}
