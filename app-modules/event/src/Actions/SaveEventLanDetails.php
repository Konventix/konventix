<?php

declare(strict_types=1);

namespace Konventix\Event\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Event\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Event\Data\LanDetailsData;
use Konventix\Event\Enums\Permission;
use Konventix\Event\Events\EventStateChangeRecorded;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\EventLanDetails;
use Konventix\Event\Publishing\LanDetailOptions;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Caching\BrandCache;

/**
 * Saves an event's LAN details and its "not listed in LAN directories"
 * switch (D-PUB-01, D-PUB-02, #757) into the event's one record, created on
 * the first save. The right is the one that edits the event
 * (`event.update-event`); the event's brand must sit inside the console
 * scope (R19).
 *
 * A policy may only carry bits the standard names for its field
 * (`LanDetailOptions`); anything else is refused as a validation error, so a
 * hand-built request cannot publish a flag no directory understands.
 *
 * Audited as `event.lan-details-saved`; the context holds the switch, never
 * the values. The brand's LPPS cache scope moves after commit so the
 * document follows the save without waiting for its TTL.
 */
final class SaveEventLanDetails implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::UpdateEvent;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(Event $event, LanDetailsData $data): EventLanDetails
    {
        $this->guardFlags($data);

        return DB::transaction(function () use ($event, $data): EventLanDetails {
            $details = EventLanDetails::withoutBrandScope()->where('event_id', $event->getKey())->first();

            if ($details === null) {
                $details = new EventLanDetails;
                $details->forceFill(['brand_id' => $event->brand_id, 'event_id' => $event->getKey()]);
            }

            $details->fill([
                'not_listed' => $data->notListed,
                'attendance_mode' => $data->attendanceMode,
                'sleeping' => $data->sleeping,
                'has_showers' => $data->hasShowers,
                'alcohol_policy' => $data->alcoholPolicy,
                'smoking_policy' => $data->smokingPolicy,
                'age_policy' => $data->agePolicy,
                'food_policy' => $data->foodPolicy,
                'network_mbps' => $data->networkMbps,
                'internet_mbps' => $data->internetMbps,
                'wifi_mbps' => $data->wifiMbps,
            ])->save();

            EventStateChangeRecorded::dispatch('event.lan-details-saved', (string) $event->getKey(), $event->brand_id, [
                'not_listed' => $details->not_listed,
            ]);

            $brandId = $event->brand_id;
            DB::afterCommit(static function () use ($brandId): void {
                app(BrandCache::class)->bumpScope($brandId, 'lpps');
            });

            return $details;
        });
    }

    private function guardFlags(LanDetailsData $data): void
    {
        $errors = [];

        foreach (LanDetailOptions::PROPERTIES as $property => [$field]) {
            if (($data->{$property} & ~LanDetailOptions::maskOf($field)) !== 0) {
                $errors[$property] = __('That choice is not one of the offered options.');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
