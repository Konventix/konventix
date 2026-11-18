<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Search\EntryFootprintSource;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * #800: the account page's competition-entries line is the entrant panel's
 * Query, narrowed to the teams the person is on; null (no line) without its
 * capability.
 */
function entryFootprintViewer(array $permissions): array
{
    [$operator, $admin] = identityConsoleAdmin($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'ef-'.Str::lower(Str::random(6))]);
    identityConsoleSignIn($operator, $admin);

    return [$admin, $brand];
}

it('counts the entries whose team an account is a member of', function (): void {
    [$admin, $brand] = entryFootprintViewer(['platform.access-admin', 'competition.view-competitions']);
    $person = User::factory()->create();

    app(BrandContext::class)->set($brand);
    $competition = Competition::factory()->create();
    $mine = Entrant::factory()->create(['competition_id' => $competition->getKey()]);
    Entrant::factory()->create(['competition_id' => $competition->getKey()]);
    $team = CompetitionTeam::withoutBrandScope()->findOrFail($mine->competition_team_id);
    DB::table('competition_team_members')->insert([
        'id' => (string) Str::ulid(), 'brand_id' => $brand->getKey(), 'competition_team_id' => $team->getKey(), 'user_id' => $person->getKey(),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $source = new EntryFootprintSource;

    expect($source->count(Actor::fromPrincipal($admin), (string) $person->getKey(), app(ConsoleScope::class)->brandIds()))->toBe(1)
        ->and($source->count(Actor::fromPrincipal($admin), (string) $person->getKey(), []))->toBe(0);
});

it('answers null without the competitions capability', function (): void {
    [$admin, $brand] = entryFootprintViewer(['platform.access-admin']);

    expect((new EntryFootprintSource)->count(Actor::fromPrincipal($admin), (string) Str::ulid(), [(string) $brand->getKey()]))->toBeNull();
});
