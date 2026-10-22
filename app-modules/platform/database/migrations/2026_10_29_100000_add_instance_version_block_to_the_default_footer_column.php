<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Caching\InvalidateBrandCache;
use Konventix\Platform\Footer\DefaultFooterVersion;

return new class extends Migration
{
    private const string BLOCK = 'instance-version';

    /**
     * D-PLT-18: the hard-coded "Version x.y" line in `AppFooter.vue` is gone,
     * and the version is an `instance-version` block in a footer column. This
     * puts the block where the line was, so no operator's footer loses it:
     * into the first operator-wide column that has room, or — for an operator
     * without one — into a new heading-less column of its own
     * (`Footer\DefaultFooterVersion` says why that column, and what it costs).
     *
     * Idempotent: an operator-wide column that already holds the block is
     * left alone, so a second run adds nothing. Existing columns and their
     * blocks are never reordered or rewritten beyond the one appended block.
     * A fresh database has no operator yet, and `konventix:install` places the
     * block for the one it creates.
     */
    public function up(): void
    {
        app(DefaultFooterVersion::class)->forEveryOperator();
    }

    /**
     * Takes the block out again — the release before this one has no such
     * block, and an unknown block renders nothing — and removes a column
     * left without heading and blocks, which is exactly what `up()` creates.
     * A column the operator emptied of everything else and left a heading on
     * stays, with its heading.
     */
    public function down(): void
    {
        $changed = [];

        foreach (DB::table('footer_columns')->get(['id', 'operator_id', 'brand_id', 'heading', 'blocks']) as $column) {
            $blocks = json_decode((string) $column->blocks, true) ?: [];
            $kept = array_values(array_filter($blocks, fn (array $block): bool => ($block['type'] ?? null) !== self::BLOCK));

            if (count($kept) === count($blocks)) {
                continue;
            }

            $changed[$column->operator_id] = true;

            if ($kept === [] && ($column->heading === null || $column->heading === '')) {
                DB::table('footer_columns')->where('id', $column->id)->delete();

                continue;
            }

            DB::table('footer_columns')->where('id', $column->id)->update([
                'blocks' => json_encode($kept, JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
        }

        // Query-builder writes fire no model event: the footer is cached per brand.
        foreach (array_keys($changed) as $operatorId) {
            app(InvalidateBrandCache::class)->footerReplaced((string) $operatorId, null);
        }
    }
};
