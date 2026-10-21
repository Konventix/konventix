<?php

declare(strict_types=1);

namespace Konventix\Resources\Plans;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Resources\Data\PlanDocumentData;
use Konventix\Resources\Enums\ElementKind;
use Konventix\Resources\Events\StationChanged;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Station;

/**
 * Projects the `station` elements of a plan document into `resource_stations`
 * (ADR-0086), the way `SavePlan` projects places into `resources`. Called by
 * `SavePlan`, `PublishPlan` and `UnpublishPlan` inside their transaction,
 * under the plan row's lock; it is the only writer of the table and returns
 * the events the caller dispatches after the commit.
 *
 * `rows()` is pure: world position and heading come from the parent chain
 * (`PlanGeometry`), the heading normalised to `[0, 360)` and rounded to two
 * decimals so a stored value compares equal to the next save's.
 *
 * @phpstan-type StationRow array{id: string, name: string, type: string, x_mm: int, y_mm: int, heading_degrees: float, active: bool}
 */
final class StationProjector
{
    /**
     * @return array<string, StationRow>
     */
    public static function rows(PlanDocumentData $document): array
    {
        $geometry = new PlanGeometry($document);
        $rows = [];

        foreach ($geometry->ofKind(ElementKind::Station) as $station) {
            $transform = $geometry->worldTransform($station->id);
            [$x, $y] = $transform->apply(0, 0);

            $rows[$station->id] = [
                'id' => $station->id,
                'name' => trim((string) $station->label),
                'type' => (string) $station->stationType?->value,
                'x_mm' => (int) round($x),
                'y_mm' => (int) round($y),
                'heading_degrees' => self::heading($transform->rotationDegrees()),
                'active' => $station->active ?? true,
            ];
        }

        return $rows;
    }

    /**
     * Degrees clockwise from the plan's top edge, in `[0, 360)`, two
     * decimals. Rounding first and wrapping second keeps `359.999` at `0`
     * rather than at `360`.
     */
    public static function heading(float $degrees): float
    {
        $wrapped = fmod(fmod(round($degrees, 2), 360.0) + 360.0, 360.0);

        // `+ 0.0` turns a negative zero into a plain one.
        return round($wrapped, 2) + 0.0;
    }

    /**
     * Brings the table in line with the document. Returns one event per
     * station that appeared, came back, left, or changed name, type or the
     * active switch; position and heading are written without an event.
     *
     * @return list<StationChanged>
     */
    public function project(Plan $plan, PlanDocumentData $document): array
    {
        $rows = self::rows($document);
        $published = $plan->published_at !== null;

        /** @var array<string, Station> $current */
        $current = Station::withoutBrandScope()
            ->withTrashed()
            ->where('plan_id', $plan->id)
            ->get()
            ->keyBy('id')
            ->all();

        $events = [];

        foreach ($current as $id => $station) {
            if (isset($rows[$id]) || $station->deleted_at !== null) {
                continue;
            }

            $station->delete();
            $events[] = $this->event($plan, $station, published: $published, removed: true);
        }

        $now = now();
        $upserts = [];

        foreach ($rows as $id => $row) {
            $existing = $current[$id] ?? null;
            $announce = $existing === null
                || $existing->deleted_at !== null
                || $this->announcedFieldChanged($existing, $row);

            $upserts[] = [
                'id' => $id,
                'brand_id' => $plan->brand_id,
                'plan_id' => $plan->id,
                'event_id' => $plan->event_id,
                'name' => $row['name'],
                'type' => $row['type'],
                'x_mm' => $row['x_mm'],
                'y_mm' => $row['y_mm'],
                'heading_degrees' => $row['heading_degrees'],
                'active' => $row['active'],
                'is_published' => $published,
                'deleted_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if ($announce) {
                $events[] = new StationChanged(
                    stationId: $id,
                    planId: $plan->id,
                    eventId: $plan->event_id,
                    brandId: $plan->brand_id,
                    name: $row['name'],
                    type: $row['type'],
                    active: $row['active'],
                    published: $published,
                    removed: false,
                );
            }
        }

        if ($upserts !== []) {
            Station::withoutBrandScope()->upsert($upserts, ['id'], [
                'name', 'type', 'x_mm', 'y_mm', 'heading_degrees', 'active', 'is_published', 'deleted_at', 'updated_at',
            ]);
        }

        return $events;
    }

    /**
     * The plan was published or withdrawn: the flag follows it on every
     * live station, and each one that moved is announced. Idempotent — a
     * station already in the state sends nothing.
     *
     * @return list<StationChanged>
     */
    public function publish(Plan $plan, bool $published): array
    {
        $events = [];

        $stations = Station::withoutBrandScope()
            ->where('plan_id', $plan->id)
            ->where('is_published', ! $published)
            ->get();

        foreach ($stations as $station) {
            $station->forceFill(['is_published' => $published])->save();
            $events[] = $this->event($plan, $station, published: $published, removed: false);
        }

        return $events;
    }

    /**
     * The station ids of the document that already belong to another plan or
     * another brand, keyed the way the editor highlights them
     * (`document.elements.<index>.id`) — the station twin of
     * `PlanDiff::foreignIds()`. A copied document would otherwise take over
     * the row of the plan it was copied from.
     *
     * @return array<string, list<string>>
     */
    public function foreignErrors(Plan $plan, PlanDocumentData $document): array
    {
        $ids = [];

        foreach ($document->elements as $element) {
            if ($element->kind === ElementKind::Station) {
                $ids[] = $element->id;
            }
        }

        if ($ids === []) {
            return [];
        }

        $foreign = Station::withoutBrandScope()
            ->withTrashed()
            ->whereIn('id', $ids)
            ->where(fn (Builder $query): Builder => $query
                ->where('plan_id', '!=', $plan->id)
                ->orWhere('brand_id', '!=', $plan->brand_id))
            ->pluck('id')
            ->all();

        $errors = [];

        foreach ($document->elements as $index => $element) {
            if (in_array($element->id, $foreign, true)) {
                $errors["document.elements.{$index}.id"] = [__('This station id already exists under another plan or brand.')];
            }
        }

        return $errors;
    }

    /**
     * @param  StationRow  $row
     */
    private function announcedFieldChanged(Station $station, array $row): bool
    {
        return $station->name !== $row['name']
            || $station->type->value !== $row['type']
            || $station->active !== $row['active'];
    }

    private function event(Plan $plan, Station $station, bool $published, bool $removed): StationChanged
    {
        return new StationChanged(
            stationId: $station->id,
            planId: $plan->id,
            eventId: $plan->event_id,
            brandId: $plan->brand_id,
            name: $station->name,
            type: $station->type->value,
            active: $station->active,
            published: $published,
            removed: $removed,
        );
    }
}
