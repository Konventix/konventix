<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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
 * same moment waits and then sees the selection (Resolved item 14).
 */
final class SyncEventSponsors
{
    /**
     * @param  list<string>  $sponsorIds
     */
    public function handle(EventSummary $summary, array $sponsorIds): void
    {
        if (count($sponsorIds) !== count(array_unique($sponsorIds))) {
            throw ValidationException::withMessages(['sponsorIds' => __('A sponsor can be chosen only once.')]);
        }

        DB::transaction(function () use ($summary, $sponsorIds): void {
            // Locks the rows; FOR UPDATE cannot ride on an aggregate, so the ids are plucked and counted here.
            $known = $sponsorIds === [] ? [] : Sponsor::withoutBrandScope()
                ->forBrand($summary->brand_id)
                ->whereKey($sponsorIds)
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

            foreach ($sponsorIds as $position => $sponsorId) {
                $row = new EventSponsor([
                    'event_id' => $summary->event_id,
                    'sponsor_id' => $sponsorId,
                    'position' => $position,
                ]);
                $row->brand_id = $summary->brand_id;
                $row->save();
            }
        });
    }
}
