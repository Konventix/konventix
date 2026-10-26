<?php

declare(strict_types=1);

use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcasePeopleSeeder;
use Database\Seeders\Demo\Showcase\ShowcasePurge;
use Database\Seeders\Demo\Showcase\ShowcaseRefused;
use Database\Seeders\Demo\Showcase\ShowcaseSeeder;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Entrant;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\AssignRoleToUser;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Brands\BrandHostResolver;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Role;
use Konventix\Registration\Models\Registration;
use Konventix\Support\Models\SupportEscalationGroup;
use Konventix\Support\Models\SupportEscalationStage;

/*
 * `konventix:seed --showcase --reset` (D-DEMO-07) on the complete showcase:
 * one `--showcase` run with all six real slices, shared by the file, so the
 * purge meets every kind of row the showcase writes. Before it, a "real"
 * brand with members, an event, a registration with its order, a
 * competition with an entrant, and the operator-wide rows a real instance
 * holds (footer, legal texts, theme catalogue, a favorite, an escalation
 * stage and group) are put in place and snapshotted.
 *
 * The purge must hand back exactly that snapshot: every row the showcase
 * wrote gone, every other row byte for byte as it was. The seed after a
 * reset is the foundation's alone here (the slices stubbed for it): on the
 * snapshot's database, ShowcaseIntegrationTest already proves a seed
 * complete, so a purge that restores the snapshot exactly leaves nothing for
 * a second full run to prove. The recovery from a half-finished run, the
 * repeat runs and the scheduler paths are ShowcaseResetRunsTest's, the
 * refusals ShowcaseRefusalsTest's.
 */
beforeEach(function (): void {
    Storage::fake(mediaDiskNameForTest());
    Storage::fake((string) config('filesystems.exports_disk', 'exports'));
    fakeShowcaseDocumentsForTest();

    seedShowcaseOncePerFileForTest($this, before: function (): void {
        showcaseForeignFixtureForTest();
        resetForeignTradeForTest();
        showcaseForeignSnapshotForTest(showcaseTableSnapshotForTest());
    });
});

/**
 * The real brand's trade, beside the foreign fixture: a registration and
 * its paid order with a line, a competition with an entrant, and an
 * operator-wide escalation stage and group with a member.
 */
function resetForeignTradeForTest(): void
{
    $operator = Operator::query()->orderBy('created_at')->firstOrFail();
    $real = Brand::query()->where('slug', 'real-lan')->sole();
    $member = User::query()->whereIn('id', BrandMembership::withoutBrandScope()->where('brand_id', $real->getKey())->select('user_id'))->orderBy('id')->firstOrFail();

    app(BrandContext::class)->set($real);

    $event = Event::query()->where('slug', 'real-lan-2026')->sole();
    $registration = Registration::factory()->create(['registrant_user_id' => $member->getKey()]);
    $order = Order::factory()->settles('registration', $registration->getKey())->forPayer($member->getKey())->create();
    OrderLine::factory()->forOrder($order)->create();
    $competition = Competition::factory()->forEvent($event->getKey())->create();
    Entrant::factory()->create(['competition_id' => $competition->getKey()]);

    app(BrandContext::class)->forget();

    $stage = SupportEscalationStage::query()->create(['operator_id' => $operator->getKey(), 'position' => 1, 'delay_minutes' => 0, 'pause_at_night' => false]);
    $group = SupportEscalationGroup::query()->create(['operator_id' => $operator->getKey(), 'name' => 'Bereitschaft']);
    DB::table('support_escalation_group_members')->insert(['group_id' => $group->getKey(), 'user_id' => $member->getKey()]);
    DB::table('support_escalation_stage_groups')->insert(['stage_id' => $stage->getKey(), 'group_id' => $group->getKey()]);
}

/**
 * An orga member of the real brand who practises on the demo brand, as on
 * staging: enrolled there and holding its Brand Admin role.
 */
function resetOrgaMemberOnDemoForTest(): User
{
    $demo = showcaseBrandForTest();
    $orga = User::query()->whereIn('id', BrandMembership::withoutBrandScope()->where('brand_id', Brand::query()->where('slug', 'real-lan')->value('id'))->select('user_id'))->orderBy('id')->firstOrFail();

    app(BrandContext::class)->set($demo);
    BrandMembership::query()->create(['user_id' => $orga->getKey(), 'first_seen_at' => now()]);
    app(ActionDispatcher::class)->as(Actor::system('platform:test'))
        ->dispatch(AssignRoleToUser::class, Role::query()->where('brand_id', $demo->getKey())->where('name', 'Brand Admin')->sole(), $orga->getKey());
    app(BrandContext::class)->forget();

    return $orga;
}

/**
 * Per table, the rows of `$after` that `$before` does not hold and the rows
 * of `$before` that `$after` lost.
 *
 * @param  array<string, list<string>>  $before
 * @param  array<string, list<string>>  $after
 * @return array<string, array{added: int, lost: int}>
 */
function resetSnapshotDifferenceForTest(array $before, array $after): array
{
    $difference = [];

    foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $table) {
        $added = count(array_diff($after[$table] ?? [], $before[$table] ?? []));
        $lost = count(array_diff($before[$table] ?? [], $after[$table] ?? []));

        if ($added > 0 || $lost > 0) {
            $difference[$table] = ['added' => $added, 'lost' => $lost];
        }
    }

    ksort($difference);

    return $difference;
}

it('removes every row the showcase wrote and leaves every other row as it was', function () {
    $brand = showcaseBrandForTest();
    $orga = resetOrgaMemberOnDemoForTest();
    $mediaDisk = Storage::disk(mediaDiskNameForTest());
    $exports = DataSubjectRequest::query()->whereNotNull('archive_path')->pluck('archive_path')->all();

    expect($mediaDisk->allFiles($brand->getKey()))->not->toBeEmpty()
        ->and($exports)->not->toBeEmpty();

    $result = app(ShowcasePurge::class)->purge($brand);

    // The database is the snapshot taken before the showcase ran: nothing
    // the showcase (or the orga member on it) wrote is left, nothing else
    // moved.
    expect(resetSnapshotDifferenceForTest(showcaseForeignSnapshotForTest(), showcaseTableSnapshotForTest()))->toBe([])
        ->and(Brand::query()->where('slug', 'demo')->exists())->toBeFalse()
        ->and(User::query()->where('email', 'like', '%@'.Persona::EMAIL_DOMAIN)->exists())->toBeFalse()
        ->and($orga->refresh()->exists)->toBeTrue();

    // The files went with the rows; the summary says what went.
    expect($mediaDisk->allFiles($brand->getKey()))->toBe([])
        ->and(collect($exports)->filter(fn (string $path): bool => Storage::disk((string) config('filesystems.exports_disk', 'exports'))->exists($path))->all())->toBe([])
        ->and($result->brandId)->toBe($brand->getKey())
        ->and($result->accounts)->toBe(ShowcasePeopleSeeder::MEMBER_COUNT + count(Persona::cases()))
        ->and($result->rows['events'])->toBe(7)
        ->and($result->rows['brands'])->toBe(1)
        ->and($result->files)->toBeGreaterThan(count($exports))
        ->and($result->rolesLost)->toBe(["{$orga->email} (Brand Admin)"]);
});

it('resets the showcase through the command: removes it, seeds it again and leaves every other row as it was', function () {
    $old = showcaseBrandForTest();
    $oldEvents = Event::withoutBrandScope()->where('brand_id', $old->getKey())->pluck('id')->all();
    $oldAnna = User::query()->where('email', Persona::Anna->email())->sole();
    resetOrgaMemberOnDemoForTest();

    // The host map caches which brand answers on demo.localhost.
    expect(app(BrandHostResolver::class)->brandForHost('demo.localhost')?->getKey())->toBe($old->getKey());

    // The seed after the purge is the foundation's alone (see the header).
    stubShowcaseSlicesForTest(ShowcaseSeeder::SLICES);

    [$exitCode, $output] = runShowcaseSeedForTest(['--reset' => true]);

    $before = showcaseForeignSnapshotForTest();
    $after = showcaseTableSnapshotForTest();
    $new = showcaseBrandForTest();
    $foreignBrands = Brand::query()->whereKeyNot($new->getKey())->pluck('id')->all();

    expect($exitCode)->toBe(0, $output)
        ->and($output)->toContain("Removed the brand Konventix Demo ({$old->getKey()})")
        ->and($output)->toContain('Created the brand Konventix Demo on demo.localhost.')
        ->and($output)->toMatch('/Persona password for all seven personas \(shown only now\): [A-Za-z0-9]{16}/')
        ->and($output)->toContain('grant them again on the new one')
        ->and($new->getKey())->not->toBe($old->getKey())
        ->and(Event::withoutBrandScope()->whereIn('id', $oldEvents)->exists())->toBeFalse()
        ->and(User::query()->whereKey($oldAnna->getKey())->exists())->toBeFalse();

    // Every row that was there before the showcase is still there, byte for
    // byte, and nothing was added for another brand.
    foreach ($before as $table => $rows) {
        expect(array_values(array_diff($rows, $after[$table] ?? [])))->toBe([], "{$table}: rows changed or removed");

        if (Schema::hasColumn($table, 'brand_id')) {
            $added = array_diff($after[$table] ?? [], $rows);
            $foreign = array_filter($added, fn (string $row): bool => in_array(json_decode($row, true)['brand_id'] ?? null, $foreignBrands, true));

            expect(array_values($foreign))->toBe([], "{$table}: rows added for another brand");
        }
    }

    // The showcase stands again: seven events in their stages, the people,
    // and the brand answers on its host.
    $events = Event::withoutBrandScope()->where('brand_id', $new->getKey())->get()->keyBy('slug');

    expect($events)->toHaveCount(7)
        ->and($events['demo-lan-archiv']->state)->toBe(EventLifecycleState::Archived)
        ->and($events['demo-turniertag-abgesagt']->state)->toBe(EventLifecycleState::Cancelled)
        ->and($events->first(fn (Event $event): bool => str_starts_with($event->slug, ShowcaseStage::LIVE_SLUG_PREFIX))?->state)->toBe(EventLifecycleState::Running)
        ->and(User::query()->where('email', 'like', '%@'.Persona::EMAIL_DOMAIN)->count())->toBe(ShowcasePeopleSeeder::MEMBER_COUNT + count(Persona::cases()))
        ->and(MediaItem::withoutBrandScope()->where('brand_id', $new->getKey())->exists())->toBeTrue();

    // The reset moved the cached host map on to the new brand.
    expect(app(BrandHostResolver::class)->brandForHost('demo.localhost')?->getKey())->toBe($new->getKey())
        ->and(test()->get('http://demo.localhost/')->assertSuccessful()->viewData('page')['props']['name'])->toBe('Konventix Demo');
});

it('refuses when a showcase account also belongs to another brand, and deletes nothing', function () {
    $real = Brand::query()->where('slug', 'real-lan')->sole();
    app(BrandContext::class)->set($real);
    BrandMembership::query()->create(['user_id' => User::query()->where('email', Persona::Anna->email())->value('id'), 'first_seen_at' => now()]);
    app(BrandContext::class)->forget();
    $counts = showcaseRowCountsForTest();

    [$exitCode, $output] = runShowcaseSeedForTest(['--reset' => true]);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('--reset stops, nothing was deleted')
        ->and($output)->toContain('brand_memberships: 1 row(s), also of brand real-lan')
        ->and(showcaseRowCountsForTest())->toBe($counts);
});

it('refuses when a showcase account sits in the operator\'s escalation group', function () {
    DB::table('support_escalation_group_members')->insert([
        'group_id' => SupportEscalationGroup::query()->where('name', 'Bereitschaft')->value('id'),
        'user_id' => User::query()->where('email', ShowcasePeopleSeeder::memberEmail(2))->value('id'),
    ]);

    expect(fn () => app(ShowcasePurge::class)->purge(showcaseBrandForTest()))
        ->toThrow(ShowcaseRefused::class, 'support_escalation_group_members: 1 row(s), also of the operator setting support_escalation_groups');

    expect(showcaseBrandForTest()->exists)->toBeTrue();
});
