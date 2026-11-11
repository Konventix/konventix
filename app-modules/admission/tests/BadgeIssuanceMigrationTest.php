<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Konventix\Admission\Models\BadgeIssuance;

/**
 * The badge ledger migration of #759 has to survive the way back and forward
 * again: the production rehearsal of 2026-11-11 rolled the 0.43.3 batch back and
 * migrated again, and the second run stopped on the template foreign key that
 * `down()` had not restored.
 */
function badgeLedgerMigration(): object
{
    return require __DIR__.'/../database/migrations/2026_11_09_110000_add_medium_and_route_to_badge_issuances.php';
}

/** @return list<string> */
function badgeIssuanceKeyColumns(): array
{
    return collect(Schema::getForeignKeys('badge_issuances'))->pluck('columns')->flatten()->values()->all();
}

it('restores the template key on the way back and drops it again on the way forward', function (): void {
    $migration = badgeLedgerMigration();

    $migration->down();

    expect(Schema::hasColumn('badge_issuances', 'badge_template_id'))->toBeTrue()
        ->and(Schema::hasColumn('badge_issuances', 'medium'))->toBeFalse()
        ->and(badgeIssuanceKeyColumns())->toContain('badge_template_id');

    $migration->up();

    expect(Schema::hasColumn('badge_issuances', 'document_media_id'))->toBeTrue()
        ->and(Schema::hasColumn('badge_issuances', 'medium'))->toBeTrue()
        ->and(badgeIssuanceKeyColumns())->not->toContain('badge_template_id')
        ->and(badgeIssuanceKeyColumns())->not->toContain('document_media_id');
});

it('runs forward when the template key is already gone', function (): void {
    $migration = badgeLedgerMigration();
    $migration->down();
    Schema::table('badge_issuances', function (Blueprint $table): void {
        $table->dropForeign(['badge_template_id']);
    });

    $migration->up();

    expect(Schema::hasColumn('badge_issuances', 'document_media_id'))->toBeTrue()
        ->and(badgeIssuanceKeyColumns())->not->toContain('badge_template_id');
});

it('empties an A6 media id on the way back instead of failing on the template key', function (): void {
    $this->withBrand();
    $a6 = BadgeIssuance::factory()->create(['document_media_id' => (string) Str::ulid(), 'medium' => 'a6']);
    $label = BadgeIssuance::factory()->create(['document_media_id' => null]);
    $migration = badgeLedgerMigration();

    $migration->down();

    expect(DB::table('badge_issuances')->where('id', $a6->getKey())->value('badge_template_id'))->toBeNull()
        ->and(DB::table('badge_issuances')->where('id', $label->getKey())->exists())->toBeTrue();

    $migration->up();
});
