<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The badge ledger learns what was issued and by which way (#759, D-BDG-25):
 * `medium` (label, a6) and `route` (entrance, console, batch, download), so a
 * reprint means "an earlier entry of the same medium" and a label after an A6
 * is no reprint. Existing rows are labels, which is what the column default
 * says; their route stays unknown (NULL).
 *
 * `badge_template_id` becomes `document_media_id`, the Platform media ULID of
 * the A6 PDF that was used (a plain ULID without a foreign key, ADR-0014); the
 * old foreign key to `badge_templates` goes, as the console badge is retired
 * (D-BDG-27). Additive for the data: no row is rewritten.
 *
 * The way back restores the foreign key, so a rollback followed by a new
 * upgrade runs (the production rehearsal of 2026-11-11 found it missing): a
 * value that is no badge template (an A6 media ULID) is emptied first, and
 * `up()` drops the key only where it exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->hasTemplateForeignKey()) {
            Schema::table('badge_issuances', function (Blueprint $table): void {
                $table->dropForeign(['badge_template_id']);
            });
        }

        Schema::table('badge_issuances', function (Blueprint $table): void {
            $table->renameColumn('badge_template_id', 'document_media_id');
            $table->string('medium', 20)->default('label');
            $table->string('route', 20)->nullable();

            $table->index(['admission_id', 'medium']);
        });
    }

    public function down(): void
    {
        Schema::table('badge_issuances', function (Blueprint $table): void {
            $table->dropIndex(['admission_id', 'medium']);
            $table->dropColumn(['medium', 'route']);
        });

        Schema::table('badge_issuances', function (Blueprint $table): void {
            $table->renameColumn('document_media_id', 'badge_template_id');
        });

        if (! Schema::hasTable('badge_templates')) {
            return;
        }

        DB::table('badge_issuances')
            ->whereNotNull('badge_template_id')
            ->whereNotIn('badge_template_id', DB::table('badge_templates')->select('id'))
            ->update(['badge_template_id' => null]);

        Schema::table('badge_issuances', function (Blueprint $table): void {
            $table->foreign('badge_template_id')->references('id')->on('badge_templates')->nullOnDelete();
        });
    }

    private function hasTemplateForeignKey(): bool
    {
        foreach (Schema::getForeignKeys('badge_issuances') as $key) {
            if ($key['columns'] === ['badge_template_id']) {
                return true;
            }
        }

        return false;
    }
};
