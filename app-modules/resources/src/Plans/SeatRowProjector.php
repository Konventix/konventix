<?php

declare(strict_types=1);

namespace Konventix\Resources\Plans;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Konventix\Resources\Data\PlanDocumentData;
use Konventix\Resources\Data\PlanElementData;
use Konventix\Resources\Data\SeatRowData;
use Konventix\Resources\Enums\ElementKind;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\SeatRow;

/**
 * Projects the `seatRows` of a plan document into `resource_seat_rows`
 * (ADR-0090, D-RES-09), the way `SavePlan` projects places into `resources`
 * and `StationProjector` projects stations. Called by `SavePlan` inside its
 * transaction, under the plan row's lock; it is the only writer of the table.
 * The two columns on the places (`seat_row_id`, `seat_row_position`) are
 * written by `SavePlan::project()` from `positions()`, in the same upsert as
 * the rest of the place.
 *
 * `rows()` and `positions()` are pure. A row's members are the `place`
 * elements whose `seatRowId` names it; a name that is no entry of the
 * document's `seatRows` is no membership (`PlanInvariants` refuses such a
 * document before any projection runs, this only keeps the pure readers
 * total). The position is the place's 1-based place in the natural order of
 * its ref — the key falls back to the label, then to the id — the order
 * `FulfilResourceClaims` already books by: the text before the trailing digit
 * run first, then the run as a number, so `A-2` comes before `A-10`. The
 * client mirror is `rowOrder.ts`; change one and you change both.
 *
 * @phpstan-type RowProjection array{id: string, label: string, groups_only: bool, seat_count: int}
 * @phpstan-type PlacePosition array{row_id: string, position: int}
 */
final class SeatRowProjector
{
    /**
     * @return array<string, RowProjection> keyed by row id
     */
    public static function rows(PlanDocumentData $document): array
    {
        $counts = [];

        foreach (self::members($document) as $rowId => $members) {
            $counts[$rowId] = count($members);
        }

        $rows = [];

        foreach ($document->seatRows as $row) {
            $rows[$row->id] = [
                'id' => $row->id,
                'label' => trim($row->label),
                'groups_only' => $row->groupsOnly,
                'seat_count' => $counts[$row->id] ?? 0,
            ];
        }

        return $rows;
    }

    /**
     * Where each place of a row sits in it: place id => row id and 1-based
     * position. A place in no row has no entry.
     *
     * @return array<string, PlacePosition>
     */
    public static function positions(PlanDocumentData $document): array
    {
        $positions = [];

        foreach (self::members($document) as $rowId => $members) {
            usort($members, self::compare(...));

            foreach ($members as $index => $place) {
                $positions[$place->id] = ['row_id' => $rowId, 'position' => $index + 1];
            }
        }

        return $positions;
    }

    /**
     * The natural order of two places of a row: the key's text before its
     * trailing digit run, the run as a number (no run first), the whole key,
     * the id. Binary string comparison, so a save and a test agree on any
     * database collation.
     */
    public static function compare(PlanElementData $a, PlanElementData $b): int
    {
        $keyA = $a->ref ?? $a->label ?? $a->id;
        $keyB = $b->ref ?? $b->label ?? $b->id;

        [$prefixA, $digitsA] = self::split($keyA);
        [$prefixB, $digitsB] = self::split($keyB);

        return strcmp($prefixA, $prefixB)
            ?: self::compareDigits($digitsA, $digitsB)
            ?: strcmp($keyA, $keyB)
            ?: strcmp($a->id, $b->id);
    }

    /**
     * Brings the table in line with the document: removed rows are
     * soft-deleted, the rest are upserted with their label, switch and seat
     * count. Writes no event — nothing outside Resources hears about a row in
     * this slice.
     */
    public function project(Plan $plan, PlanDocumentData $document): void
    {
        $rows = self::rows($document);

        /** @var array<string, SeatRow> $current */
        $current = SeatRow::withoutBrandScope()
            ->withTrashed()
            ->where('plan_id', $plan->id)
            ->get()
            ->keyBy('id')
            ->all();

        $removed = [];
        $relabelled = [];

        foreach ($current as $id => $row) {
            if ($row->deleted_at !== null) {
                continue;
            }

            if (! isset($rows[$id])) {
                $removed[] = $id;
            } elseif ($row->label !== $rows[$id]['label']) {
                $relabelled[] = $id;
            }
        }

        if ($removed !== []) {
            // SoftDeletes turns this into `deleted_at = now()`: the row leaves
            // the partial label index and keeps its id for the claim history.
            SeatRow::withoutBrandScope()->whereIn('id', $removed)->delete();
        }

        if ($relabelled !== []) {
            // `resource_seat_rows_plan_label_unique` is a partial unique
            // index, checked row by row inside the upsert: two rows swapping
            // labels, or one taking the label another gives up in the same
            // save, would hit 23505 halfway through. The row's own id is a
            // label no other live row can have (26 characters, unique), so
            // freeing the old labels first makes the order of the upsert
            // irrelevant — the trick `SavePlan` plays on the places' refs.
            SeatRow::withoutBrandScope()
                ->whereIn('id', $relabelled)
                ->update(['label' => DB::raw('id')]);
        }

        $now = now();
        $upserts = [];

        foreach ($rows as $id => $row) {
            $upserts[] = [
                'id' => $id,
                'brand_id' => $plan->brand_id,
                'plan_id' => $plan->id,
                'event_id' => $plan->event_id,
                'label' => $row['label'],
                'groups_only' => $row['groups_only'],
                'seat_count' => $row['seat_count'],
                'deleted_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($upserts !== []) {
            SeatRow::withoutBrandScope()->upsert($upserts, ['id'], [
                'label', 'groups_only', 'seat_count', 'deleted_at', 'updated_at',
            ]);
        }
    }

    /**
     * Locks the rows of the plan this save touches, so a checkout that holds
     * one of them (design §6.2 step 3, `SKIP LOCKED`) and this save never
     * decide on a stale picture of the same row: whichever comes second sees
     * the other's claim or membership. The rows a changed, added or removed
     * place leaves or joins, in id order. Called inside the save's
     * transaction, before the conflicts are re-detected.
     */
    public function lockTouched(Plan $plan, PlanDiffResult $diff): void
    {
        $ids = [];

        foreach ([...array_keys($diff->changed), ...$diff->removed] as $placeId) {
            $before = ($diff->current[$placeId] ?? null)?->seat_row_id;

            if ($before !== null) {
                $ids[$before] = true;
            }
        }

        foreach ([...array_keys($diff->changed), ...$diff->added] as $placeId) {
            $after = $diff->rows[$placeId]['seat_row_id'] ?? null;

            if ($after !== null) {
                $ids[$after] = true;
            }
        }

        if ($ids === []) {
            return;
        }

        $ordered = array_keys($ids);
        sort($ordered, SORT_STRING);

        SeatRow::withoutBrandScope()
            ->where('plan_id', $plan->id)
            ->whereIn('id', $ordered)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * The row ids of the document that already belong to another plan or
     * another brand, keyed the way the editor highlights them
     * (`document.seatRows.<index>.id`) — the row twin of
     * `PlanDiff::foreignIds()`. A copied document would otherwise take over
     * the row of the plan it was copied from.
     *
     * @return array<string, list<string>>
     */
    public function foreignErrors(Plan $plan, PlanDocumentData $document): array
    {
        $ids = array_map(static fn (SeatRowData $row): string => $row->id, $document->seatRows);

        if ($ids === []) {
            return [];
        }

        $foreign = SeatRow::withoutBrandScope()
            ->withTrashed()
            ->whereIn('id', $ids)
            ->where(fn (Builder $query): Builder => $query
                ->where('plan_id', '!=', $plan->id)
                ->orWhere('brand_id', '!=', $plan->brand_id))
            ->pluck('id')
            ->all();

        $errors = [];

        foreach ($document->seatRows as $index => $row) {
            if (in_array($row->id, $foreign, true)) {
                $errors["document.seatRows.{$index}.id"] = [__('This row id already exists under another plan or brand.')];
            }
        }

        return $errors;
    }

    /**
     * The places of each row, by row id, in document order.
     *
     * @return array<string, list<PlanElementData>>
     */
    private static function members(PlanDocumentData $document): array
    {
        $known = [];

        foreach ($document->seatRows as $row) {
            $known[$row->id] = true;
        }

        $members = [];

        foreach ($document->elements as $element) {
            if ($element->kind === ElementKind::Place && $element->seatRowId !== null && isset($known[$element->seatRowId])) {
                $members[$element->seatRowId][] = $element;
            }
        }

        return $members;
    }

    /**
     * @return array{0: string, 1: ?string} the text before the trailing digit run, and the run
     */
    private static function split(string $key): array
    {
        if (preg_match('/^(.*?)([0-9]+)$/su', $key, $matches) === 1) {
            return [$matches[1], $matches[2]];
        }

        return [$key, null];
    }

    /** A missing run first, then the runs as numbers of any length. */
    private static function compareDigits(?string $a, ?string $b): int
    {
        if ($a === null || $b === null) {
            return ($a === null ? 0 : 1) <=> ($b === null ? 0 : 1);
        }

        $a = ltrim($a, '0');
        $b = ltrim($b, '0');

        return strlen($a) <=> strlen($b) ?: strcmp($a, $b);
    }
}
