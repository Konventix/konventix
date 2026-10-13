<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Pages\TournamentPages;
use Konventix\Identity\Models\User;

it('serves the public tournament page from a 15 s cache and then refreshes', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = competitionPublicEvent($brand->getKey());
    $slug = 'event-'.strtolower($eventId);
    [$competition] = competitionFieldWithRosters(2, ['event_id' => $eventId, 'slug' => 'cup', 'status' => CompetitionStatus::Running]);
    $url = "/events/{$slug}/tournaments/cup";

    $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->where('page.competition.name', $competition->name));
    Competition::withoutBrandScope()->whereKey($competition->getKey())->toBase()->update(['name' => 'Renamed']);

    $this->app->forgetScopedInstances();
    $this->get($url)->assertInertia(fn ($p) => $p->where('page.competition.name', $competition->name));

    $this->travel(16)->seconds();
    $this->app->forgetScopedInstances();
    $this->get($url)->assertInertia(fn ($p) => $p->where('page.competition.name', 'Renamed'));
});

it('serves the tournaments index from the same short cache', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = competitionPublicEvent($brand->getKey());
    $slug = 'event-'.strtolower($eventId);
    [$competition] = competitionFieldWithRosters(2, ['event_id' => $eventId, 'slug' => 'cup', 'status' => CompetitionStatus::Running]);

    $this->get("/events/{$slug}/tournaments")->assertOk()->assertInertia(fn ($p) => $p->where('page.competitions.0.name', $competition->name));
    Competition::withoutBrandScope()->whereKey($competition->getKey())->toBase()->update(['name' => 'Renamed']);

    $this->app->forgetScopedInstances();
    $this->get("/events/{$slug}/tournaments")->assertInertia(fn ($p) => $p->where('page.competitions.0.name', $competition->name));

    $this->travel(16)->seconds();
    $this->app->forgetScopedInstances();
    $this->get("/events/{$slug}/tournaments")->assertInertia(fn ($p) => $p->where('page.competitions.0.name', 'Renamed'));
});

it('keeps the viewer part live on top of the cached public part for two different users', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = competitionPublicEvent($brand->getKey());
    $slug = 'event-'.strtolower($eventId);
    [, $field] = competitionFieldWithRosters(2, ['event_id' => $eventId, 'slug' => 'cup', 'status' => CompetitionStatus::Running]);
    $url = "/events/{$slug}/tournaments/cup";

    $member = competitionProofMember($field[0]);
    $outsider = User::factory()->create();
    $teamName = CompetitionTeam::query()->whereKey($field[0]->competition_team_id)->value('name');

    // The guest request fills the cache first.
    $this->get($url)->assertInertia(fn ($p) => $p->where('page.viewer.signedIn', false)->where('page.viewer.enteredTeamName', null));

    $this->app->forgetScopedInstances();
    $this->actingAs($member)->get($url)->assertInertia(fn ($p) => $p
        ->where('page.viewer.signedIn', true)
        ->where('page.viewer.enteredTeamName', $teamName));

    $this->app->forgetScopedInstances();
    $this->actingAs($outsider)->get($url)->assertInertia(fn ($p) => $p
        ->where('page.viewer.signedIn', true)
        ->where('page.viewer.enteredTeamName', null));

    auth()->logout();
    $this->app->forgetScopedInstances();
    $this->get($url)->assertInertia(fn ($p) => $p->where('page.viewer.signedIn', false));
});

it('renders organizer markdown to safe html and caches it by content', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    [$competition] = competitionFieldWithRosters(2, ['event_id' => $eventId, 'description' => '**bold** <script>x</script>']);
    $pages = app(TournamentPages::class);
    $competition->refresh();
    $stage = competitionGeneratedStage($competition);

    $html = $pages->detail($competition, $stage)->descriptionHtml;
    expect($html)->toContain('<strong>bold</strong>')->not->toContain('<script>');

    Cache::store((string) config('cache.brand_store'))->flush();
    $competition->description = 'changed';
    expect($pages->detail($competition, $stage)->descriptionHtml)->toContain('changed')
        ->and($pages->detail($competition, $stage)->descriptionHtml)->toContain('changed');
});
