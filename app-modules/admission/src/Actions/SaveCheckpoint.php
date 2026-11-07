<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\AdmissionActionRecorded;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EventStation;
use Konventix\Admission\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Creates or renames a door checkpoint from the console (entrance PWA design
 * §4.3). Only doors: the console checkpoint (`kind = console`) is the
 * operator console's own and never listed or renamed. Names are unique among
 * the event's doors, compared case-insensitively, because door staff pick a
 * checkpoint by name.
 *
 * The event is Admission's summary row, so the brand is the event's own
 * (ADR-0010) and the dispatcher sees it (addendum §3.2).
 *
 * `$handsOverPickups` makes the door a pickup point (ADR-0087 point 6): its
 * devices may hand over pre-ordered goods. Null keeps what the door has (a
 * new door is not one), so a caller that only renames never switches it off.
 *
 * `$stationId` is the station of the event's plan the door stands at
 * (D-ADM-09, #620), from Admission's own `admission_event_stations`; **null
 * clears it**, so a caller sends the door's whole form. A station is accepted
 * when it is the event's own (brand and event), published, active and not
 * removed — checked only when it is *chosen*: a door whose station has since
 * left the plan keeps the binding and can still be renamed with it. It never
 * touches `hands_over_pickups` (ADR-0087 point 10): where a door stands and
 * what its devices are trusted with are two decisions.
 */
final class SaveCheckpoint implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageCheckpoints;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    /**
     * @throws ValidationException
     */
    public function handle(EventSummary $event, ?Checkpoint $checkpoint, string $name, ?bool $handsOverPickups = null, ?string $stationId = null): Checkpoint
    {
        $brandId = $event->brand_id;
        $eventId = $event->event_id;
        $name = trim($name);

        return DB::transaction(function () use ($brandId, $eventId, $checkpoint, $name, $handsOverPickups, $stationId): Checkpoint {
            if ($checkpoint !== null && ! $this->isDoorOf($checkpoint, $brandId, $eventId)) {
                throw ValidationException::withMessages([
                    'checkpoint' => __('Only a door checkpoint of this event can be renamed.'),
                ]);
            }

            $taken = Checkpoint::withoutBrandScope()
                ->doors()
                ->where('brand_id', $brandId)
                ->where('event_id', $eventId)
                ->when($checkpoint !== null, fn ($query) => $query->whereKeyNot($checkpoint?->id))
                ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
                ->exists();

            if ($taken) {
                throw ValidationException::withMessages([
                    'name' => __('This event already has a checkpoint with that name.'),
                ]);
            }

            if ($stationId !== null && $stationId !== $checkpoint?->station_id) {
                $this->assertStationIsOffered($brandId, $eventId, $stationId);
            }

            if ($checkpoint === null) {
                $checkpoint = new Checkpoint([
                    'event_id' => $eventId,
                    'name' => $name,
                    'kind' => CheckpointKind::Door,
                    'hands_over_pickups' => $handsOverPickups ?? false,
                    'station_id' => $stationId,
                ]);
                $checkpoint->forceFill(['brand_id' => $brandId])->save();
                $this->record('admission.checkpoint-saved', $checkpoint, ['created' => true]);

                return $checkpoint;
            }

            $checkpoint->forceFill([
                'name' => $name,
                'hands_over_pickups' => $handsOverPickups ?? $checkpoint->hands_over_pickups,
                'station_id' => $stationId,
            ])->save();
            $this->record('admission.checkpoint-saved', $checkpoint, ['created' => false]);

            return $checkpoint;
        });
    }

    /**
     * @param  array<string, scalar|null>  $context
     */
    private function record(string $action, Checkpoint $checkpoint, array $context): void
    {
        AfterCommit::dispatch(new AdmissionActionRecorded($action, $checkpoint->id, $checkpoint->brand_id, [
            'event_id' => $checkpoint->event_id,
            'name' => $checkpoint->name,
            ...$context,
        ]));
    }

    /**
     * The station is found by its id alone — the read model's only key — and
     * then held to the checkpoint's own brand and event, so another event's or
     * brand's station reads exactly like an unknown id and nothing about it is
     * confirmed.
     *
     * @throws ValidationException
     */
    private function assertStationIsOffered(string $brandId, string $eventId, string $stationId): void
    {
        $station = EventStation::withoutBrandScope()->whereKey($stationId)->first();

        if ($station === null
            || $station->brand_id !== $brandId
            || $station->event_id !== $eventId
            || ! $station->isOnPlan()) {
            throw ValidationException::withMessages([
                'stationId' => __('Choose a station that is on the published plan of this event.'),
            ]);
        }
    }

    private function isDoorOf(Checkpoint $checkpoint, string $brandId, string $eventId): bool
    {
        return $checkpoint->brand_id === $brandId
            && $checkpoint->event_id === $eventId
            && $checkpoint->kind === CheckpointKind::Door;
    }
}
