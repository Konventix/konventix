<?php

declare(strict_types=1);

namespace Konventix\Event\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Event\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Event\Actions\Concerns\SavesVenueDetails;
use Konventix\Event\Data\VenueData;
use Konventix\Event\Enums\Permission;
use Konventix\Event\Events\EventStateChangeRecorded;
use Konventix\Event\Events\VenueUpdated;
use Konventix\Event\Models\Venue;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Media\MediaLibrary;

/**
 * Updates a venue's address, arrival details and pictures (SPEC.md "Public
 * contract" — `VenueUpdated`). The slug, the pictures' brand ownership and
 * the media library's usage rows are settled in
 * `Concerns\SavesVenueDetails`, shared with `CreateVenue`.
 */
final class UpdateVenue implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand, SavesVenueDetails;

    public static function capability(): BackedEnum
    {
        return Permission::ManageVenues;
    }

    /** R19: the venue's brand must be in the console scope. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function __construct(private readonly MediaLibrary $media) {}

    public function handle(Venue $venue, VenueData $data): Venue
    {
        return DB::transaction(function () use ($venue, $data): Venue {
            $this->guardOwnedImages($this->media, $venue->brand_id, $data);

            $before = $venue->image_media_ids;

            $venue->forceFill([
                ...$data->toModelAttributes(),
                'slug' => $this->resolveSlug($venue->brand_id, $data, $venue),
            ])->save();

            $this->syncImageUsage($this->media, $venue, $before, $venue->image_media_ids);

            event(new VenueUpdated(
                venueId: $venue->id,
                brandId: $venue->brand_id,
                name: $venue->name,
                city: $venue->city,
                countryCode: $venue->country_code,
            ));

            EventStateChangeRecorded::dispatch('venue.updated', $venue->id, $venue->brand_id);

            return $venue->refresh();
        });
    }
}
