<?php

declare(strict_types=1);

namespace Konventix\Agenda\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Agenda\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Agenda\Data\AgendaItemData;
use Konventix\Agenda\Enums\CompetitionPauseFlag;
use Konventix\Agenda\Enums\ItemState;
use Konventix\Agenda\Enums\Permission;
use Konventix\Agenda\Events\AgendaActionRecorded;
use Konventix\Agenda\Events\AgendaItemRescheduled;
use Konventix\Agenda\Models\AgendaItem;
use Konventix\Agenda\Models\EventSummary;
use Konventix\Agenda\Models\Location;
use Konventix\Agenda\Models\Track;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Writes one programme entry, new or existing (design §4.2).
 *
 * Three things it is careful about:
 *
 * 1. The brand comes from the caller, not from context. The editor runs on
 *    the operator admin host, which resolves no brand (ADR-0029), so
 *    `brand_id` is force-filled before the first save and
 *    `BelongsToBrand`'s creating hook finds it already set.
 * 2. Both instants are anchored with `CarbonImmutable::parse()->utc()`
 *    before they touch the model. Eloquent's datetime cast writes the
 *    wall-clock digits it is handed without converting the zone, so
 *    "15:00+01:00" would otherwise land in the column as 15:00 UTC — an
 *    hour late, silently. Sub-project A paid for this lesson.
 * 3. `AgendaItemRescheduled` is emitted only when an *already published*
 *    item's times actually changed. Editing a draft moves nothing anybody
 *    has seen, and re-saving a published item with the same times is not
 *    news (design §7). Since #364 it is also emitted when only the
 *    competition pause flag or its factor changes on a published item —
 *    that is Competition's cue to update or delete its projected pause.
 *
 * Since #364: the pause flag (`competitionPause`/`competitionPauseFactor`,
 * competition board design §8.2) is refused unless both `startsAt` and
 * `endsAt` resolve to an instant — an open-ended item cannot bound a pause.
 * A draft may still carry the flag; it takes effect once published.
 *
 * `AgendaItemRescheduled` goes out through `AfterCommit`, like `PublishAgendaItem`'s (#662).
 *
 * `state` is not written here on purpose — see `AgendaItemData`.
 */
final class SaveAgendaItem implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageAgenda;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        // The posted brand, and — for an existing item — the item's own: the
        // brand a caller names must not be a way to edit somebody else's row.
        $item = $arguments[3] ?? null;

        return $this->mayActOnBrand($actor, (string) ($arguments[1] ?? ''))
            && ($item === null || $this->mayActOnRows($actor, [$item]))
            && ($actor->type === ActorType::System || $this->referencesBelongToBrand(
                (string) ($arguments[0] ?? ''),
                (string) ($arguments[1] ?? ''),
                $arguments[2] ?? null,
            ));
    }

    /**
     * The posted event, track and location are plain ULIDs from the browser
     * (no FK across modules): each must be the posted brand's own, and the
     * track and location this event's. Escapes `BrandScope` — the editor runs
     * on the admin host, where the scope reads zero rows (ADR-0029).
     */
    private function referencesBelongToBrand(string $eventId, string $brandId, mixed $data): bool
    {
        if (! EventSummary::withoutBrandScope()->where('brand_id', $brandId)->where('event_id', $eventId)->exists()) {
            return false;
        }

        if (! $data instanceof AgendaItemData) {
            return true;
        }

        foreach ([[Track::class, $data->trackId], [Location::class, $data->locationId]] as [$model, $id]) {
            if ($id !== null && ! $model::withoutBrandScope()->where('brand_id', $brandId)->where('event_id', $eventId)->whereKey($id)->exists()) {
                return false;
            }
        }

        return true;
    }

    public function handle(string $eventId, string $brandId, AgendaItemData $data, ?AgendaItem $item = null): AgendaItem
    {
        $startsAt = self::instant($data->startsAt);
        $endsAt = self::instant($data->endsAt);

        $flag = $data->competitionPause === null ? null : CompetitionPauseFlag::from($data->competitionPause);
        $factor = $flag === CompetitionPauseFlag::Slow ? round((float) $data->competitionPauseFactor, 2) : null;

        if ($flag !== null && ($startsAt === null || $endsAt === null)) {
            throw ValidationException::withMessages([
                'competitionPause' => __('Only an item with a start and an end can pause tournaments.'),
            ]);
        }

        $flagChanged = $item !== null
            && ($item->competition_pause !== $flag || $item->competitionPauseFactor() !== $factor);

        $rescheduled = $item !== null
            && $item->state === ItemState::Published
            && (! self::sameInstant($item->starts_at, $startsAt) || ! self::sameInstant($item->ends_at, $endsAt) || $flagChanged);

        $saved = DB::transaction(function () use ($eventId, $brandId, $data, $item, $startsAt, $endsAt, $flag, $factor): AgendaItem {
            $saved = $item ?? new AgendaItem;

            if (! $saved->exists) {
                $saved->forceFill([
                    'brand_id' => $brandId,
                    'state' => ItemState::Draft,
                ]);
            }

            $saved->fill([
                'event_id' => $eventId,
                'track_id' => $data->trackId,
                'location_id' => $data->locationId,
                'title' => $data->title,
                'description' => $data->description,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'location_note' => $data->locationNote,
                'speaker' => $data->speaker,
                'competition_pause' => $flag,
                'competition_pause_factor' => $factor,
            ])->save();

            return $saved;
        });

        if ($rescheduled) {
            AfterCommit::dispatch(new AgendaItemRescheduled(
                agendaItemId: $saved->id,
                eventId: $saved->event_id,
                brandId: $saved->brand_id,
                startsAt: $saved->starts_at?->toIso8601String(),
                endsAt: $saved->ends_at?->toIso8601String(),
                competitionPause: $saved->competition_pause?->value,
                competitionPauseFactor: $saved->competitionPauseFactor(),
                title: $saved->title,
            ));
        }

        AgendaActionRecorded::dispatch($item === null ? 'agenda.item-created' : 'agenda.item-updated', $saved->id, $saved->brand_id, ['event_id' => $saved->event_id, 'title' => $saved->title]);

        return $saved;
    }

    /**
     * The posted string as an instant, anchored to UTC. See the class
     * docblock for why the `->utc()` is not decoration.
     */
    private static function instant(?string $value): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::parse($value)->utc();
    }

    /**
     * Two instants are the same moment, or both absent. `equalTo()` rather
     * than `==` so that an item read back from Postgres compares against a
     * freshly parsed string by the moment they name, not by their objects.
     */
    private static function sameInstant(?CarbonImmutable $stored, ?CarbonImmutable $posted): bool
    {
        if ($stored === null || $posted === null) {
            return $stored === null && $posted === null;
        }

        return $stored->equalTo($posted);
    }
}
