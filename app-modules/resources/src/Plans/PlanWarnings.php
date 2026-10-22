<?php

declare(strict_types=1);

namespace Konventix\Resources\Plans;

use Konventix\Resources\Data\PlanDocumentData;
use Konventix\Resources\Data\PlanElementData;
use Konventix\Resources\Data\PlanWarningData;
use Konventix\Resources\Enums\ElementKind;
use Konventix\Resources\Enums\PlanWarningCode;

/**
 * Non-blocking findings (design §6.1 step 5): places that overlap inside the
 * same zone, and places outside every zone. Both are computed on world
 * boxes, so a rotated group is judged where it actually lies.
 *
 * A plan without zones gets no "outside" warnings — every place would be one,
 * and a first sketch without zones is a normal state of a plan.
 *
 * Two findings are about rows (ADR-0090, design §4.3): a row that mixes
 * places of several categories (`row_mixed_categories`), and a groups-only
 * row in which singles already sit (`row_groups_only_occupied`) — they stay,
 * the switch only keeps the next single out. The second needs the bookings,
 * which this class does not read: the caller hands in the ids of the places
 * `RowBookings::takenBySingles()` found.
 */
final class PlanWarnings
{
    /**
     * @param  list<string>  $takenBySingles  places of groups-only rows that a single ticket or a reservation holds
     * @return list<PlanWarningData>
     */
    public static function collect(PlanDocumentData $document, array $takenBySingles = []): array
    {
        $geometry = new PlanGeometry($document);
        $zones = $geometry->ofKind(ElementKind::Zone);
        $places = $geometry->ofKind(ElementKind::Place);
        $warnings = [];

        /** @var array<string, list<PlanElementData>> $byZone */
        $byZone = [];

        foreach ($places as $place) {
            $zone = $geometry->ancestorOfKind($place->id, ElementKind::Zone);

            if ($zone !== null) {
                $byZone[$zone->id][] = $place;
            }
        }

        foreach ($byZone as $members) {
            $count = count($members);

            for ($i = 0; $i < $count; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $a = $members[$i];
                    $b = $members[$j];

                    if ($geometry->worldBox($a->id)->overlaps($geometry->worldBox($b->id))) {
                        $warnings[] = new PlanWarningData(
                            code: PlanWarningCode::Overlap,
                            placeIds: [$a->id, $b->id],
                            message: __('Places :first and :second overlap.', ['first' => self::name($a), 'second' => self::name($b)]),
                        );
                    }
                }
            }
        }

        $warnings = [...$warnings, ...self::rowWarnings($document, $takenBySingles)];

        if ($zones === []) {
            return $warnings;
        }

        $zoneBoxes = array_map(fn (PlanElementData $zone): Box => $geometry->worldBox($zone->id), $zones);

        foreach ($places as $place) {
            $box = $geometry->worldBox($place->id);
            $inside = false;

            foreach ($zoneBoxes as $zoneBox) {
                if ($zoneBox->contains($box)) {
                    $inside = true;
                    break;
                }
            }

            if (! $inside) {
                $warnings[] = new PlanWarningData(
                    code: PlanWarningCode::OutsideZone,
                    placeIds: [$place->id],
                    message: __('Place :ref lies outside every zone.', ['ref' => self::name($place)]),
                );
            }
        }

        return $warnings;
    }

    /**
     * @param  list<string>  $takenBySingles
     * @return list<PlanWarningData>
     */
    private static function rowWarnings(PlanDocumentData $document, array $takenBySingles): array
    {
        $warnings = [];

        foreach ($document->seatRows as $row) {
            $members = array_values(array_filter(
                $document->elements,
                static fn (PlanElementData $element): bool => $element->kind === ElementKind::Place && $element->seatRowId === $row->id,
            ));

            $categories = array_unique(array_map(
                static fn (PlanElementData $element): string => (string) $element->resourceTypeId,
                $members,
            ));

            if (count($categories) > 1) {
                $warnings[] = new PlanWarningData(
                    code: PlanWarningCode::RowMixedCategories,
                    placeIds: array_map(static fn (PlanElementData $element): string => $element->id, $members),
                    message: __('Row :label mixes places of several categories.', ['label' => $row->label]),
                );
            }

            if (! $row->groupsOnly) {
                continue;
            }

            $taken = array_values(array_filter(
                array_map(static fn (PlanElementData $element): string => $element->id, $members),
                static fn (string $id): bool => in_array($id, $takenBySingles, true),
            ));

            if ($taken !== []) {
                $warnings[] = new PlanWarningData(
                    code: PlanWarningCode::RowGroupsOnlyOccupied,
                    placeIds: $taken,
                    message: __('Row :label is groups only, but :count of its places are already taken by other tickets.', [
                        'label' => $row->label,
                        'count' => (string) count($taken),
                    ]),
                );
            }
        }

        return $warnings;
    }

    private static function name(PlanElementData $element): string
    {
        return $element->ref ?? $element->label ?? $element->id;
    }
}
