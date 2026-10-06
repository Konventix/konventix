<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Content\Models\ContentEntry;
use Konventix\Platform\Models\Brand;

/**
 * #285 (spec B8, operator: authored content moves): news, pages and
 * announcements the closed account wrote are the survivor's.
 */
it('moves authored entries to the survivor', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $entry = ContentEntry::factory()->published()->create(['author_user_id' => $closed]);
    $other = ContentEntry::factory()->create();

    $report = identityMergeDispatch($survivor, $closed);

    expect($entry->refresh()->author_user_id)->toBe($survivor)
        ->and($other->refresh()->author_user_id)->not->toBe($survivor)
        ->and(identityMergeLines($report, 'content'))->toBe([['module' => 'content', 'what' => 'Authored news and pages', 'count' => 1]]);

    expect(identityMergeDispatch($survivor, $closed)->toArray())->toBe(['moved' => [], 'conflicts' => []]);
});

it("moves a second brand's entries too", function (): void {
    $this->withBrand();
    $other = Brand::factory()->create();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $own = ContentEntry::factory()->create(['author_user_id' => $closed]);
    $elsewhere = ContentEntry::factory()->create(['author_user_id' => $closed, 'brand_id' => $other->getKey()]);

    $report = identityMergeDispatch($survivor, $closed);

    expect($own->refresh()->author_user_id)->toBe($survivor)
        ->and($elsewhere->refresh()->author_user_id)->toBe($survivor)
        ->and(identityMergeLines($report, 'content')[0]['count'])->toBe(2);
});
