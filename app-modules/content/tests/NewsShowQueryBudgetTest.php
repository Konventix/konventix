<?php

declare(strict_types=1);

use Konventix\Content\Models\ContentEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\Interactions\PostComment;
use Konventix\Platform\Interactions\Subjects;

/**
 * The query budget of a news entry with comments for a guest (0.24.0 spec
 * §7), from a warm per-brand cache. The comment count varies to show the
 * page does not ask once per comment.
 */
function newsBudgetEntry(int $comments): string
{
    $entry = ContentEntry::factory()->published()->create(['comments_enabled' => true]);
    $subject = app(Subjects::class)->resolve('content', 'entry', $entry->id, null);

    for ($i = 0; $i < $comments; $i++) {
        app(PostComment::class)->handle($subject, User::factory()->create(), "Comment {$i}");
    }

    return '/news/'.$entry->slug;
}

it('serves a news entry with comments within its query budget', function (): void {
    $this->withBrand();
    $few = newsBudgetEntry(1);
    $many = newsBudgetEntry(5);

    queryBudgetQueries(fn () => $this->get($few)->assertOk());
    $fewQueries = queryBudgetQueries(fn () => $this->get($few)->assertOk());
    $manyQueries = queryBudgetQueries(fn () => $this->get($many)->assertOk());

    // measured 2026-10-12; lower is fine, higher fails (14 before Task 6; 10 with the brand and operator rows from the cache, 0.24.2 B8, 9 measured).
    // +1 over the local count: the parallel CI suite counts one query more on
    // some runs (main pipelines 2684/2686, not pinned yet, see platform TODO);
    // a failure lists the queries.
    expect(count($manyQueries))->toBeLessThanOrEqual(10, implode("\n", $manyQueries))
        ->and(count($manyQueries))->toBe(count($fewQueries));
});
