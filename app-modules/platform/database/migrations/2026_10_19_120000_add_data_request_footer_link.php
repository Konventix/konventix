<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Platform\Caching\BrandCache;

return new class extends Migration
{
    /**
     * The public data-request form (`/privacy/request`, ADR-0050 §4) existed
     * but nothing linked to it (#532). The footer is the operator's own
     * content, so this adds one ordinary operator-wide row per operator —
     * "Meine Daten anfragen", after the existing ones — which the operator can
     * rename, move or delete under Inhalte › Fußzeile like any other. An
     * operator that already links the form is left alone.
     *
     * Not reversed: by the time anyone rolls back, the row is the operator's.
     */
    public function up(): void
    {
        $now = now();

        $operatorIds = DB::table('operators')->pluck('id');

        foreach ($operatorIds as $operatorId) {
            $linked = DB::table('footer_links')
                ->where('operator_id', $operatorId)
                ->whereIn('url', ['/privacy/request', '/privacy/requests'])
                ->exists();

            if ($linked) {
                continue;
            }

            $position = (int) DB::table('footer_links')
                ->where('operator_id', $operatorId)
                ->whereNull('brand_id')
                ->max('position');

            DB::table('footer_links')->insert([
                'id' => (string) Str::ulid(),
                'operator_id' => $operatorId,
                'brand_id' => null,
                'label' => 'Meine Daten anfragen',
                'kind' => 'url',
                'url' => '/privacy/request',
                'dialog_key' => null,
                'opens_in_new_tab' => false,
                'position' => $position + 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // The footer prop is cached per brand (0.24.0 §4a); a footer
            // write bumps every brand of the operator, and so does this one.
            $brandCache = app(BrandCache::class);

            foreach (DB::table('brands')->where('operator_id', $operatorId)->pluck('id') as $brandId) {
                $brandCache->bump($brandId);
            }
        }
    }

    public function down(): void {}
};
