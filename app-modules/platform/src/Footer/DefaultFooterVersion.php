<?php

declare(strict_types=1);

namespace Konventix\Platform\Footer;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Platform\Blocks\Types\InstanceVersionBlock;
use Konventix\Platform\Data\Blocks\InstanceVersionBlockData;
use Konventix\Platform\Models\FooterColumn;
use Konventix\Platform\Models\Operator;

/**
 * Puts the `instance-version` block into an operator's default footer column
 * (D-PLT-18), so the version line `AppFooter.vue` used to hard-code is still
 * there once it is a block: "the default column is migrated to carry it so
 * nothing disappears".
 *
 * **The default column** is the first operator-wide column (lowest position)
 * that still has room — an operator-wide column shows on every brand the
 * operator runs, so one block reaches them all, where a brand's own column
 * would reach one. An operator without an operator-wide column gets one: no
 * heading, the version block alone, first in the grid. That is a visible new
 * strip above the bottom bar for such an operator, and it is the price of
 * the line not disappearing; they can move or delete it like any column.
 *
 * Callers: the data migration (every operator that exists), `konventix:install`
 * (an operator it has just created) and the demo seed. Never a recurring job:
 * an operator who removes the block has decided, and nothing puts it back.
 *
 * Idempotent per operator: an operator-wide column that already holds the
 * block is left alone. Writes through Eloquent, so the footer's cached
 * rendering is invalidated by the models' own observer.
 */
final class DefaultFooterVersion
{
    /** `FooterColumnsData`'s `Max(4)`: the editor refuses a fifth column. */
    public const int MAX_COLUMNS = 4;

    /** `FooterColumnData`'s `Max(6)`: a seventh block would block the next save. */
    public const int MAX_BLOCKS = 6;

    public const string ADDED = 'added';

    public const string CREATED = 'created';

    public const string PRESENT = 'present';

    /** Four columns of six blocks each: no room, nothing written. */
    public const string FULL = 'full';

    /**
     * @return array<string, int> how many operators ended in each state
     */
    public function forEveryOperator(): array
    {
        $outcomes = [self::ADDED => 0, self::CREATED => 0, self::PRESENT => 0, self::FULL => 0];

        foreach (Operator::query()->pluck('id') as $operatorId) {
            $outcomes[$this->forOperator((string) $operatorId)]++;
        }

        return $outcomes;
    }

    /**
     * @return self::ADDED|self::CREATED|self::PRESENT|self::FULL
     */
    public function forOperator(string $operatorId): string
    {
        return DB::transaction(function () use ($operatorId): string {
            $columns = FooterColumn::query()
                ->where('operator_id', $operatorId)
                ->whereNull('brand_id')
                ->orderBy('position')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $block = ['type' => InstanceVersionBlock::KEY, 'data' => (new InstanceVersionBlockData)->toArray()];

            foreach ($columns as $column) {
                foreach ($column->blocks?->toArray() ?? [] as $existing) {
                    if (($existing['type'] ?? null) === InstanceVersionBlock::KEY) {
                        return self::PRESENT;
                    }
                }
            }

            foreach ($columns as $column) {
                $blocks = $column->blocks?->toArray() ?? [];

                if (count($blocks) < self::MAX_BLOCKS) {
                    $column->fill(['blocks' => [...$blocks, $block]])->save();

                    return self::ADDED;
                }
            }

            if ($columns->count() >= self::MAX_COLUMNS) {
                Log::warning('The operator-wide footer is full; the instance-version block was not added.', ['operator_id' => $operatorId]);

                return self::FULL;
            }

            $created = new FooterColumn([
                'heading' => null,
                'blocks' => [$block],
                'position' => $columns->isEmpty() ? 0 : (int) $columns->max('position') + 1,
            ]);
            // Not fillable on purpose, the same guard `UpdateFooterColumns` relies on.
            $created->operator_id = $operatorId;
            $created->save();

            return self::CREATED;
        });
    }
}
