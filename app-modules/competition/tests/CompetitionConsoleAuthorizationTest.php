<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Konventix\Competition\Actions\AddStage;
use Konventix\Competition\Actions\CancelCompetition;
use Konventix\Competition\Actions\CloseSignup;
use Konventix\Competition\Actions\CreateCompetition;
use Konventix\Competition\Actions\CreateDiscipline;
use Konventix\Competition\Actions\FinishCompetition;
use Konventix\Competition\Actions\PublishCompetition;
use Konventix\Competition\Actions\RemoveStage;
use Konventix\Competition\Actions\ReopenSignup;
use Konventix\Competition\Actions\StartCompetition;
use Konventix\Competition\Actions\UnpublishCompetition;
use Konventix\Competition\Actions\UpdateCompetition;
use Konventix\Competition\Actions\UpdateDiscipline;
use Konventix\Competition\Data\CompetitionData;
use Konventix\Competition\Data\DisciplineData;
use Konventix\Competition\Data\StageData;
use Konventix\Competition\Desk\DeskPowers;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\DisciplineKind;
use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Queries\CompetitionsAdminQuery;
use Konventix\Competition\Queries\DisciplineChoicesQuery;
use Konventix\Competition\Queries\DisciplinesAdminQuery;
use Konventix\Competition\Queries\StagesAdminQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0015 step 4 for the competition and discipline console (addendum
 * §5.1, R26): one denial per Action (audited, logged, nothing written), the
 * Actions through the dispatcher inside the console scope, the row rule on a
 * sibling brand and on a brand with Competition off, the four console
 * Queries, the three navigation entries and the desk powers. The pages stay
 * pinned by CompetitionAdminTest, DisciplineAdminTest and
 * ConsoleOperatorScopeTest. Helpers prefixed `compConsoleAuth`.
 */
function compConsoleAuthData(string $eventId, string $disciplineId, string $slug = 'main-cup'): CompetitionData
{
    return CompetitionData::validateAndCreate(competitionAdminPayload($eventId, $disciplineId, ['slug' => $slug]));
}

function compConsoleAuthDiscipline(string $slug = 'pub-quiz'): DisciplineData
{
    return new DisciplineData(kind: DisciplineKind::Quiz, name: 'Pub quiz', slug: $slug, teamSize: 1, avgMatchMinutes: 20, allowDraws: false);
}

function compConsoleAuthStage(): StageData
{
    return new StageData(name: 'Playoffs', format: 'single_elimination', entrySource: StageEntrySource::Signup);
}

it('refuses each console Action to a person without its capability, audited and logged, and writes nothing', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $discipline = Discipline::factory()->create();
    $draft = Competition::factory()->status(CompetitionStatus::Draft)->create(['discipline_id' => $discipline->id]);
    $stage = Stage::factory()->create(['competition_id' => $draft->id]);

    foreach ([
        [CreateCompetition::class, [(string) $brand->getKey(), compConsoleAuthData($draft->event_id, $discipline->id, 'denied')]],
        [UpdateCompetition::class, [$draft, compConsoleAuthData($draft->event_id, $discipline->id, 'renamed')]],
        [PublishCompetition::class, [$draft]],
        [UnpublishCompetition::class, [$draft]],
        [CloseSignup::class, [$draft]],
        [ReopenSignup::class, [$draft]],
        [StartCompetition::class, [$draft]],
        [FinishCompetition::class, [$draft]],
        [CancelCompetition::class, [$draft]],
        [AddStage::class, [$draft, compConsoleAuthStage()]],
        [RemoveStage::class, [$stage]],
        [CreateDiscipline::class, [(string) $brand->getKey(), compConsoleAuthDiscipline('denied')]],
        [UpdateDiscipline::class, [$discipline, compConsoleAuthDiscipline('renamed')]],
    ] as [$action, $arguments]) {
        competitionAssertDenied($action, ...$arguments);
    }

    expect($draft->refresh()->status)->toBe(CompetitionStatus::Draft)
        ->and(Competition::query()->where('slug', 'denied')->exists())->toBeFalse()
        ->and(Discipline::query()->where('slug', 'denied')->exists())->toBeFalse()
        ->and(Stage::query()->where('competition_id', $draft->id)->count())->toBe(1);
});

it('runs the competition and discipline Actions through the dispatcher for the Tournament Admin', function (): void {
    [$operator, $admin] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.manage-competitions', 'competition.manage-disciplines']);
    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    $this->activateModule('competition', $brand);
    $eventId = competitionConsoleEvent($brand);
    $brandId = (string) $brand->getKey();
    app(BrandContext::class)->forget();
    competitionConsoleSignIn($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);

    $discipline = $dispatcher->dispatch(CreateDiscipline::class, $brandId, compConsoleAuthDiscipline());
    $discipline = $dispatcher->dispatch(UpdateDiscipline::class, $discipline, compConsoleAuthDiscipline('pub-quiz-2'));
    expect($discipline->slug)->toBe('pub-quiz-2');

    $competition = $dispatcher->dispatch(CreateCompetition::class, $brandId, compConsoleAuthData($eventId, $discipline->id));
    $competition = $dispatcher->dispatch(UpdateCompetition::class, $competition, compConsoleAuthData($eventId, $discipline->id, 'main-cup-2'));
    expect($competition->slug)->toBe('main-cup-2');

    $competition = $dispatcher->dispatch(PublishCompetition::class, $competition);
    expect($competition->status)->toBe(CompetitionStatus::Published);
    $competition = $dispatcher->dispatch(CloseSignup::class, $competition);
    expect($competition->status)->toBe(CompetitionStatus::SignupClosed);
    $competition = $dispatcher->dispatch(ReopenSignup::class, $competition);
    expect($competition->status)->toBe(CompetitionStatus::Published);
    $competition = $dispatcher->dispatch(UnpublishCompetition::class, $competition);
    expect($competition->status)->toBe(CompetitionStatus::Draft);

    $stage = $dispatcher->dispatch(AddStage::class, $competition, compConsoleAuthStage());
    expect($stage->sequence)->toBe(2);
    $dispatcher->dispatch(RemoveStage::class, $stage);
    expect(Stage::withoutBrandScope()->whereKey($stage->id)->exists())->toBeFalse();

    expect($dispatcher->dispatch(CancelCompetition::class, $competition)->status)->toBe(CompetitionStatus::Cancelled);
});

it('answers a sibling brand\'s row with not found, a brand id outside the scope and a brand with Competition off with a refusal', function (): void {
    [$operator, $admin] = competitionOperator();
    $a = Brand::factory()->for($operator)->create();
    $b = Brand::factory()->for($operator)->create();
    $off = Brand::factory()->for($operator)->create();
    $this->activateModule('competition', $a);
    $this->activateModule('competition', $b);
    $this->withBrand($b);
    $theirs = Competition::factory()->status(CompetitionStatus::Draft)->create();
    $this->withBrand($off);
    $dark = Competition::factory()->status(CompetitionStatus::Draft)->create();
    app(BrandContext::class)->forget();

    $user = brandConsoleUser($a, ['platform.access-admin', 'competition.view-competitions', 'competition.manage-competitions']);
    competitionConsoleSignIn($operator, $user, (string) $a->getKey());

    expect(fn () => app(ActionDispatcher::class)->dispatch(PublishCompetition::class, $theirs))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(ActionDispatcher::class)->dispatch(CreateCompetition::class, (string) $b->getKey(), compConsoleAuthData($theirs->event_id, $theirs->discipline_id, 'leak')))->toThrow(AuthorizationDenied::class);

    competitionConsoleSignIn($operator, $admin);
    expect(fn () => app(ActionDispatcher::class)->dispatch(PublishCompetition::class, $dark))->toThrow(AuthorizationDenied::class);

    expect($theirs->refresh()->status)->toBe(CompetitionStatus::Draft)
        ->and($dark->refresh()->status)->toBe(CompetitionStatus::Draft)
        ->and(Competition::withoutBrandScope()->where('slug', 'leak')->exists())->toBeFalse();
});

it('refuses each console Query to a person without its capability', function (string $query): void {
    $this->actingAs(User::factory()->create());

    expect(fn () => app(ActionDispatcher::class)->query($query, []))->toThrow(AuthorizationDenied::class);
})->with([
    'competitions' => [CompetitionsAdminQuery::class],
    'stages' => [StagesAdminQuery::class],
    'disciplines' => [DisciplinesAdminQuery::class],
    'discipline choices' => [DisciplineChoicesQuery::class],
]);

it('narrows every console Query to the console scope and searches competitions and disciplines by name', function (): void {
    [$operator] = competitionOperator();
    $a = Brand::factory()->for($operator)->create();
    $b = Brand::factory()->for($operator)->create();
    $this->withBrand($a);
    $mineDiscipline = Discipline::factory()->create(['name' => 'Alpha Quiz']);
    $mine = Competition::factory()->create(['name' => 'Alpha Cup', 'discipline_id' => $mineDiscipline->id]);
    $mineStage = Stage::factory()->create(['competition_id' => $mine->id]);
    $this->withBrand($b);
    $theirDiscipline = Discipline::factory()->create(['name' => 'Beta Quiz']);
    $theirs = Competition::factory()->create(['name' => 'Beta Cup', 'discipline_id' => $theirDiscipline->id]);
    Stage::factory()->create(['competition_id' => $theirs->id]);
    app(BrandContext::class)->forget();

    $user = brandConsoleUser($a, ['platform.access-admin', 'competition.view-competitions', 'competition.manage-disciplines']);
    competitionConsoleSignIn($operator, $user, (string) $a->getKey());
    $dispatcher = app(ActionDispatcher::class);
    $both = [(string) $a->getKey(), (string) $b->getKey()];

    expect($dispatcher->query(CompetitionsAdminQuery::class, $both)->pluck('id')->all())->toBe([$mine->id])
        ->and($dispatcher->query(CompetitionsAdminQuery::class, $both, 'alpha')->pluck('id')->all())->toBe([$mine->id])
        ->and($dispatcher->query(CompetitionsAdminQuery::class, [])->count())->toBe(0)
        ->and($dispatcher->query(StagesAdminQuery::class, $both)->pluck('id')->all())->toBe([$mineStage->id])
        ->and($dispatcher->query(DisciplinesAdminQuery::class, $both, 'quiz')->pluck('id')->all())->toBe([$mineDiscipline->id])
        ->and($dispatcher->query(DisciplineChoicesQuery::class, $both)->pluck('id')->all())->toBe([$mineDiscipline->id]);

    expect(app(ActionDispatcher::class)->as(Actor::system('competition:test'))->query(CompetitionsAdminQuery::class, $both)->count())->toBe(2);
});

it('names the page Query of each console entry and no permission', function (string $url, string $query): void {
    $items = (new ReflectionProperty(NavigationRegistry::class, 'items'))->getValue(app(NavigationRegistry::class));
    $entry = collect($items)->first(fn (NavigationItem $item): bool => $item->module === 'competition' && $item->url === $url);

    expect($entry->query)->toBe($query)
        ->and($entry->permission)->toBeNull();
})->with([
    'competitions' => ['/admin/competitions', CompetitionsAdminQuery::class],
    'board' => ['/admin/competitions/board', CompetitionsAdminQuery::class],
    'disciplines' => ['/admin/disciplines', DisciplinesAdminQuery::class],
]);

it('offers a console entry with the capability its old permission named and hides it without', function (string $query, string $capability): void {
    $this->withBrand();
    [$operator, $holder] = competitionOperator(['platform.access-admin', $capability]);
    $nobody = User::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());

    $this->actingAs($holder);
    expect(app(ActionDispatcher::class)->canQuery($query))->toBeTrue();

    $this->actingAs($nobody);
    expect(app(ActionDispatcher::class)->canQuery($query))->toBeFalse();
})->with([
    'competitions and board' => [CompetitionsAdminQuery::class, 'competition.view-competitions'],
    'disciplines' => [DisciplinesAdminQuery::class, 'competition.manage-disciplines'],
]);

it('reads the desk powers of the two default roles and of a community moderator', function (): void {
    [$operator, $desk] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.check-in-entrants', 'competition.record-results', 'competition.manage-schedule']);
    [, $moderator] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'community.moderate-community'], $operator);
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());

    $powers = DeskPowers::of(Actor::fromPrincipal($desk));
    expect($powers->checkInEntrants)->toBeTrue()
        ->and($powers->recordResults)->toBeTrue()
        ->and($powers->manageSchedule)->toBeTrue()
        ->and($powers->correctResults)->toBeFalse()
        ->and($powers->manageCompetitions)->toBeFalse()
        ->and($powers->opensDesk())->toBeTrue()
        ->and($powers->opensChatInbox())->toBeTrue()
        ->and($powers->opensProofs())->toBeTrue();

    $mod = DeskPowers::of(Actor::fromPrincipal($moderator));
    expect($mod->opensDesk())->toBeFalse()
        ->and($mod->opensChatInbox())->toBeTrue()
        ->and($mod->opensProofs())->toBeFalse();
});
