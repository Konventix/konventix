<?php

declare(strict_types=1);

namespace Konventix\Resources\Plans;

use Konventix\Resources\Data\PlanDocumentData;
use Konventix\Resources\Data\PlanElementData;
use Konventix\Resources\Enums\CapacityMode;
use Konventix\Resources\Enums\ElementKind;
use Konventix\Resources\Enums\ShapeKind;

/**
 * The structural rules of a plan document (design §6.1 step 2): every
 * `parentId` exists, no element is its own ancestor, a kind sits only where
 * `ElementKind::allowsParent()` allows, ids and refs are unique, a place
 * has a unit-mode category of this plan's event, a polygon has at least
 * three points, a station has a name, a type and the shape of a point
 * (ADR-0086).
 *
 * Pure PHP over an already-built document: the caller hands in the
 * category ids and modes it looked up, so this class needs no database and
 * runs the same way in `SavePlan`, `ValidatePlan` and a unit test. Every
 * violation is keyed the way the editor expects a 422 to be keyed,
 * `document.elements.<index>.<field>`, so `SavePlan` can pass the list
 * straight to `ValidationException::withMessages()`.
 *
 * The unit-mode check (item 6 of the 2026-09-10 fix wave, #278): nothing
 * elsewhere requires a plan-placed resource's category to be `unit` mode.
 * A quantity-mode category never arms the exclusion constraint
 * (ADR-0020), so the seat invariant would survive only through the
 * summed, locked guard ADR-0034 already calls weaker than the
 * constraint. Refusing it here, at save time, is cheaper than trusting an
 * operator never to pick the wrong category for a seat.
 *
 * Rows (ADR-0090, design §4.3): every `seatRowId` names an entry of the
 * document's `seatRows` and only a place carries one; a row has a label,
 * unique in the plan ignoring case, and at least two places. A place is in at
 * most one row by construction — it has one field. `invariants.ts` is the
 * client mirror, rule for rule, and the messages are the same catalog keys.
 */
final class PlanInvariants
{
    public const int POLYGON_MIN_POINTS = 3;

    public const int ROW_MIN_PLACES = 2;

    /**
     * @param  array<string, CapacityMode>  $categories  the plan's event's categories, id => capacity mode
     * @return list<array{path: string, message: string}>
     */
    public static function check(PlanDocumentData $document, array $categories): array
    {
        $violations = [];

        /** @var array<string, PlanElementData> $byId */
        $byId = [];

        foreach ($document->elements as $index => $element) {
            if (isset($byId[$element->id])) {
                $violations[] = self::violation($index, 'id', __('Element id is used more than once.'));

                continue;
            }

            $byId[$element->id] = $element;
        }

        $refs = [];

        $rowIds = [];

        foreach ($document->seatRows as $index => $row) {
            if (isset($rowIds[$row->id])) {
                $violations[] = self::rowViolation($index, 'id', __('Row id is used more than once.'));

                continue;
            }

            $rowIds[$row->id] = true;
        }

        /** @var array<string, int> $rowPlaces */
        $rowPlaces = [];

        foreach ($document->elements as $index => $element) {
            if ($element->seatRowId !== null) {
                if ($element->kind !== ElementKind::Place) {
                    $violations[] = self::violation($index, 'seatRowId', __('Only a place can be in a row.'));
                } elseif (! isset($rowIds[$element->seatRowId])) {
                    $violations[] = self::violation($index, 'seatRowId', __('The row does not exist.'));
                } else {
                    $rowPlaces[$element->seatRowId] = ($rowPlaces[$element->seatRowId] ?? 0) + 1;
                }
            }

            if ($element->parentId !== null) {
                $parent = $byId[$element->parentId] ?? null;

                if ($parent === null) {
                    $violations[] = self::violation($index, 'parentId', __('Parent element does not exist.'));
                } elseif (! $element->kind->allowsParent($parent->kind)) {
                    $violations[] = self::violation($index, 'parentId', __(
                        'A :kind may not be placed inside a :parent.',
                        // Lower-cased for the English sentence; a catalog that
                        // capitalises nouns writes `:Kind`/`:Parent` (ADR-0068).
                        ['kind' => mb_strtolower($element->kind->label()), 'parent' => mb_strtolower($parent->kind->label())],
                    ));
                } elseif (self::isOwnAncestor($element, $byId)) {
                    $violations[] = self::violation($index, 'parentId', __('Element is its own ancestor.'));
                }
            }

            if ($element->ref !== null) {
                if (isset($refs[$element->ref])) {
                    $violations[] = self::violation($index, 'ref', __('Ref is used more than once.'));
                }

                $refs[$element->ref] = true;
            }

            if ($element->kind === ElementKind::Place) {
                if ($element->resourceTypeId === null) {
                    $violations[] = self::violation($index, 'resourceTypeId', __('A place needs a category.'));
                } elseif (! isset($categories[$element->resourceTypeId])) {
                    $violations[] = self::violation($index, 'resourceTypeId', __("Category does not belong to this plan's event."));
                } elseif ($categories[$element->resourceTypeId] !== CapacityMode::Unit) {
                    $violations[] = self::violation($index, 'resourceTypeId', __('Category must be in unit mode to hold a place.'));
                }
            }

            if ($element->kind === ElementKind::Station) {
                if (trim((string) $element->label) === '') {
                    $violations[] = self::violation($index, 'label', __('A station needs a name.'));
                }

                if ($element->stationType === null) {
                    $violations[] = self::violation($index, 'stationType', __('A station needs a type.'));
                }

                // Its position is its origin and its heading its rotation;
                // a rectangle's origin is a corner, which would make both
                // ambiguous.
                if ($element->shape->type !== ShapeKind::Point) {
                    $violations[] = self::violation($index, 'shape.type', __('A station is a single point.'));
                }
            }

            if ($element->shape->type === ShapeKind::Polygon
                && count($element->shape->points ?? []) < self::POLYGON_MIN_POINTS) {
                $violations[] = self::violation($index, 'shape.points', __('A polygon needs at least three points.'));
            }
        }

        $labels = [];

        foreach ($document->seatRows as $index => $row) {
            $label = mb_strtolower(trim($row->label));

            if ($label === '') {
                $violations[] = self::rowViolation($index, 'label', __('A row needs a label.'));
            } elseif (isset($labels[$label])) {
                $violations[] = self::rowViolation($index, 'label', __('Row label is used more than once.'));
            }

            $labels[$label] = true;

            if (($rowPlaces[$row->id] ?? 0) < self::ROW_MIN_PLACES) {
                $violations[] = self::rowViolation($index, 'places', __('A row needs at least two places.'));
            }
        }

        return $violations;
    }

    /**
     * Walks the parent chain with a visited set, so a loop that does not
     * pass through `$element` terminates too — that loop's own members
     * report it.
     *
     * @param  array<string, PlanElementData>  $byId
     */
    private static function isOwnAncestor(PlanElementData $element, array $byId): bool
    {
        $seen = [];
        $cursor = $element->parentId;

        while ($cursor !== null) {
            if ($cursor === $element->id) {
                return true;
            }

            if (isset($seen[$cursor])) {
                return false;
            }

            $seen[$cursor] = true;
            $cursor = ($byId[$cursor] ?? null)?->parentId;
        }

        return false;
    }

    /**
     * @return array{path: string, message: string}
     */
    private static function violation(int $index, string $field, string $message): array
    {
        return ['path' => "document.elements.{$index}.{$field}", 'message' => $message];
    }

    /**
     * @return array{path: string, message: string}
     */
    private static function rowViolation(int $index, string $field, string $message): array
    {
        return ['path' => "document.seatRows.{$index}.{$field}", 'message' => $message];
    }
}
