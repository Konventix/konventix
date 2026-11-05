<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Models\Order;
use Konventix\Content\Models\ContentEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchPass;

/**
 * The typo and full-text indexes (#677, D-SRC-05): the migrations go up and
 * down, and the planner uses the indexes for the real queries the search
 * builds, not for hand-written look-alikes.
 */
const SEARCH_INDEXES = [
    'users' => ['users_name_trgm_idx', 'users_email_trgm_idx', 'users_username_trgm_idx'],
    'registration_registrants' => ['registration_registrants_display_name_trgm_idx', 'registration_registrants_email_trgm_idx', 'registration_registrants_username_trgm_idx'],
    'registrations' => ['registrations_organization_name_trgm_idx', 'registrations_billing_recipient_name_trgm_idx', 'registrations_billing_email_trgm_idx'],
    'admission_people' => ['admission_people_display_name_trgm_idx', 'admission_people_email_trgm_idx', 'admission_people_username_trgm_idx'],
    'orders' => ['orders_billing_recipient_name_trgm_idx', 'orders_billing_organization_name_trgm_idx', 'orders_billing_email_trgm_idx'],
    'content_entries' => ['content_entries_title_trgm_idx', 'content_entries_slug_trgm_idx', 'content_entries_search_fts_idx'],
    'faq_entries' => ['faq_entries_search_fts_idx'],
    'support_requests' => ['support_requests_search_fts_idx'],
    'agenda_items' => ['agenda_items_search_fts_idx'],
    'competitions' => ['competitions_search_fts_idx'],
    'events' => ['events_search_fts_idx'],
];

/** @return list<string> */
function searchIndexNames(): array
{
    return array_column(DB::select("select indexname from pg_indexes where indexname like '%\\_trgm\\_idx' or indexname like '%\\_fts\\_idx'"), 'indexname');
}

/** @return list<string> the index names a plan reads from */
function searchPlanIndexes(string $sql, array $bindings): array
{
    // A table of a few rows is cheaper to scan; the test asks whether the
    // planner CAN use the index for exactly this expression.
    DB::select("select set_config('enable_seqscan', 'off', true)");
    $plan = DB::select('EXPLAIN (FORMAT JSON) '.$sql, $bindings);
    DB::select("select set_config('enable_seqscan', 'on', true)");

    preg_match_all('/"Index Name":\s*"([^"]+)"/', (string) $plan[0]->{'QUERY PLAN'}, $found);

    return $found[1];
}

it('creates the wrapper, the extensions and every index, and takes them away again in reverse', function (): void {
    expect(array_column(DB::select("select extname from pg_extension where extname in ('pg_trgm', 'unaccent')"), 'extname'))->toContain('pg_trgm', 'unaccent')
        ->and(DB::selectOne("select provolatile from pg_proc where proname = 'konventix_unaccent'")->provolatile)->toBe('i')
        ->and(DB::selectOne("select public.konventix_unaccent('Müller Weiß Œuvre Ærø') as v")->v)->toBe('Muller Weiss OEuvre AEro')
        ->and(searchIndexNames())->toContain(...array_merge(...array_values(SEARCH_INDEXES)));

    $migrations = collect(array_merge(glob(base_path('app-modules/*/database/migrations/2026_11_05_*_add_search_index*.php')), glob(base_path('app-modules/platform/database/migrations/2026_11_05_200000_enable_trigram_and_unaccent_for_search.php'))))->sortBy(fn (string $file): string => basename($file))->values();
    expect($migrations)->toHaveCount(11);

    // Down, last migration first: the indexes depend on the wrapper.
    foreach ($migrations->reverse() as $file) {
        (require $file)->down();
    }

    expect(searchIndexNames())->toBe([])
        ->and(DB::selectOne("select count(*) c from pg_proc where proname = 'konventix_unaccent'")->c)->toBe(0);

    // Up again, and the second time over is harmless (IF NOT EXISTS).
    foreach ($migrations as $file) {
        (require $file)->up();
        (require $file)->up();
    }

    expect(searchIndexNames())->toContain(...array_merge(...array_values(SEARCH_INDEXES)));
});

it('serves a plain contains, a typo and a full-text query from their indexes', function (): void {
    $users = LikeTerm::containsOrKey(User::query(), 'muller', ['name', 'email']);
    $typo = SearchPass::run(true, fn () => LikeTerm::containsOrKey(User::query(), 'lindkvist', ['name', 'email']));
    $text = LikeTerm::containsOrKey(ContentEntry::query(), 'pineappl', ['title', 'slug'], fullText: ['title', 'teaser', 'body']);

    expect(searchPlanIndexes($users->toSql(), $users->getBindings()))->toContain('users_name_trgm_idx', 'users_email_trgm_idx');

    DB::select("select set_config('pg_trgm.word_similarity_threshold', '0.5', true)");
    expect(searchPlanIndexes($typo[0]->toSql(), $typo[0]->getBindings()))->toContain('users_name_trgm_idx')
        ->and(searchPlanIndexes($text->toSql(), $text->getBindings()))->toContain('content_entries_search_fts_idx');
});

it('serves the order billing fields, a JSON expression, from their indexes', function (): void {
    $orders = Order::query();
    $orders->where(function ($inner): void {
        LikeTerm::addMatches($inner, 'muller', ['orders.billing_party->recipientName', 'orders.billing_party->organizationName', 'orders.billing_party->email']);
    });

    expect(searchPlanIndexes($orders->toSql(), $orders->getBindings()))->toContain('orders_billing_recipient_name_trgm_idx', 'orders_billing_organization_name_trgm_idx', 'orders_billing_email_trgm_idx');
});
