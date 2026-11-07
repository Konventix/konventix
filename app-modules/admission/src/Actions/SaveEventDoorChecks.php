<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Data\EventDoorCheckData;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\AdmissionActionRecorded;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Admission\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Saves the event-wide check list as a whole (D-ENT-05, spec §4.4).
 *
 * Keys are the point: a check gets a ULID when it is created and keeps it for
 * life, so an answer stored under it on a `check_ins` row stays attributable
 * after a rename. A submitted key must therefore be one the stored list
 * already holds (a rename or reorder); anything else — a key another admin
 * deleted meanwhile, a repeat — is refused on its own row and nothing is
 * written. A row without a key is new.
 *
 * The profile is a projection of Event facts, so a first save may have to
 * create it; `reentry_policy` and `days` keep their column defaults and the
 * projectors overwrite them as they always do. Two first saves racing on the
 * unique `(brand_id, event_id)` index: the loser re-runs and finds the row.
 */
final class SaveEventDoorChecks implements AuthorizesRows, AuthorizingAction, DryRunSafe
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
     * @param  list<array{key?: string|null, label: string, scope: string}>  $checks
     * @return list<EventDoorCheckData>
     *
     * @throws ValidationException
     */
    public function handle(EventSummary $event, array $checks): array
    {
        $brandId = $event->brand_id;
        $eventId = $event->event_id;

        try {
            return DB::transaction(function () use ($brandId, $eventId, $checks): array {
                $profile = EntranceEventProfile::withoutBrandScope()
                    ->where('brand_id', $brandId)
                    ->where('event_id', $eventId)
                    ->lockForUpdate()
                    ->first();

                if ($profile === null) {
                    $profile = new EntranceEventProfile(['event_id' => $eventId]);
                    // brand_id from the event summary's own row, not ambient context (ADR-0010).
                    $profile->forceFill(['brand_id' => $brandId]);
                }

                $known = array_column($profile->eventDoorChecks(), null, 'key');
                $saved = [];
                $errors = [];
                $seen = [];

                foreach ($checks as $index => $check) {
                    $key = $check['key'] ?? null;

                    if ($key === null) {
                        $key = Str::lower((string) Str::ulid());
                    } elseif (! isset($known[$key]) || isset($seen[$key])) {
                        $errors["checks.{$index}.key"] = __('This list changed in the meantime. Reload the page and try again.');

                        continue;
                    }

                    $seen[$key] = true;
                    $saved[] = ['key' => $key, 'label' => trim($check['label']), 'scope' => $check['scope']];
                }

                if ($errors !== []) {
                    throw ValidationException::withMessages($errors);
                }

                $profile->door_checks = $saved;
                $profile->save();

                AfterCommit::dispatch(new AdmissionActionRecorded('admission.door-checks-saved', $eventId, $brandId, ['count' => count($saved)]));

                return EventDoorCheckData::ofProfile($profile);
            });
        } catch (UniqueConstraintViolationException) {
            return $this->handle($event, $checks);
        }
    }
}
