<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Resources\Actions\CreatePlan;
use Konventix\Resources\Actions\ExportPlan;
use Konventix\Resources\Actions\ImportPlan;
use Konventix\Resources\Actions\ImportPlanDocument;
use Konventix\Resources\Actions\ReleaseOperatorReservation;
use Konventix\Resources\Actions\ReservePlaceForOperator;
use Konventix\Resources\Actions\SavePlan;
use Konventix\Resources\Actions\UnpublishPlan;
use Konventix\Resources\Data\PlanData;
use Konventix\Resources\Data\PlanSaveData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\PlanVersionSource;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Plans\PlanGeometry;
use Konventix\Resources\Queries\PlanForExportQuery;
use Konventix\Resources\Queries\PlansAdminQuery;

/**
 * ADR-0015 for the plan console (addendum §2.2, §2.3, Task 4): one denial
 * per Action (audited and logged, nothing written), one allow per Action
 * through the dispatcher inside a resolved console scope, the row half for a
 * brand user and a sibling brand, the two Queries' capability and narrowing,
 * the §5 #4 order of finder and write capability, the #385 export capability
 * (R14), the canvas flag of `ImportPlan` and the export command's actor. The
 * pages themselves stay pinned by PlanAdminTest and its neighbours.
 *
 * Helpers are prefixed `planAuth`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */

/**
 * A plan with one place, in the current brand's event.
 *
 * @return array{0: Plan, 1: ResourceType, 2: BookableResource}
 */
function planAuthScene(Brand $brand): array
{
    $eventId = seatingEventWindow($brand);
    $type = ResourceType::factory()->forEvent($eventId)->create();
    $plan = Plan::factory()->create(['event_id' => $eventId]);

    return [$plan, $type, seatingPlaceRow($plan, $type, 'A-01')];
}

/**
 * Two brands of the instance operator, each with an event and a plan.
 *
 * @return array{0: Brand, 1: Brand, 2: Plan, 3: Plan, 4: string}
 */
function planAuthSiblings(string $operatorId): array
{
    $a = Brand::factory()->create(['operator_id' => $operatorId, 'slug' => 'pa-a']);
    $b = Brand::factory()->create(['operator_id' => $operatorId, 'slug' => 'pa-b']);
    $eventA = seatingEventWindow($a, 'Event A');
    $eventB = seatingEventWindow($b, 'Event B');
    $mine = Plan::factory()->create(['brand_id' => $a->getKey(), 'event_id' => $eventA, 'name' => 'Mine']);
    $theirs = Plan::factory()->create(['brand_id' => $b->getKey(), 'event_id' => $eventB, 'name' => 'Theirs']);

    return [$a, $b, $mine, $theirs, $eventB];
}

// --- the five new authorizing Actions: a denial each ------------------------

it('refuses SavePlan without manage-plans, audited and logged', function (): void {
    $brand = $this->withBrand();
    [$plan] = planAuthScene($brand);

    resourcesAssertDenied(
        SavePlan::class,
        $plan,
        new PlanSaveData(expectedVersion: $plan->version, document: seatingDocument([]), resolutions: []),
        null,
        PlanVersionSource::Editor,
    );

    expect($plan->refresh()->version)->toBe(0);
});

it('refuses UnpublishPlan without manage-plans, audited and logged', function (): void {
    $brand = $this->withBrand();
    $plan = seatingPlan(seatingEventWindow($brand), ['published_at' => now()]);

    resourcesAssertDenied(UnpublishPlan::class, $plan);

    expect($plan->refresh()->published_at)->not->toBeNull();
});

it('refuses ExportPlan without view-resources, audited and logged', function (): void {
    $brand = $this->withBrand();
    [$plan] = planAuthScene($brand);

    resourcesAssertDenied(ExportPlan::class, $plan);
});

it('refuses ReservePlaceForOperator without book-on-behalf, audited and logged', function (): void {
    $brand = $this->withBrand();
    [, , $place] = planAuthScene($brand);

    resourcesAssertDenied(ReservePlaceForOperator::class, $place, (string) Str::ulid());

    expect(ResourceBooking::withoutBrandScope()->count())->toBe(0);
});

it('refuses ReleaseOperatorReservation without book-on-behalf, audited and logged', function (): void {
    $brand = $this->withBrand();
    [, , $place] = planAuthScene($brand);
    $booking = app(ReservePlaceForOperator::class)->handle($place, (string) Str::ulid());

    resourcesAssertDenied(ReleaseOperatorReservation::class, $booking);

    expect($booking->refresh()->state)->toBe(BookingState::Confirmed);
});

// --- one allow each, through the dispatcher inside a resolved scope --------

it('saves a plan through the dispatcher for a holder of manage-plans', function (): void {
    $brand = $this->withBrand();
    [$plan, $type] = planAuthScene($brand);
    [$operator, $admin] = seatingOperator(['platform.access-admin', 'resources.manage-plans']);
    resourcesConsoleSignIn($operator, $admin);

    $result = app(ActionDispatcher::class)->dispatch(
        SavePlan::class,
        $plan,
        new PlanSaveData(expectedVersion: $plan->version, document: seatingDocument([seatingPlace($type->id, 'B-01')]), resolutions: []),
        (string) $admin->getKey(),
        PlanVersionSource::Editor,
    );

    expect($result->version)->toBe(1)
        ->and(seatingPlaces($plan)->pluck('ref')->all())->toContain('B-01');
});

it('unpublishes a plan through the dispatcher for a holder of manage-plans', function (): void {
    $brand = $this->withBrand();
    $plan = seatingPlan(seatingEventWindow($brand), ['published_at' => now()]);
    [$operator, $admin] = seatingOperator(['platform.access-admin', 'resources.manage-plans']);
    resourcesConsoleSignIn($operator, $admin);

    app(ActionDispatcher::class)->dispatch(UnpublishPlan::class, $plan);

    expect($plan->refresh()->published_at)->toBeNull();
});

it('exports a plan through the dispatcher for a holder of view-resources and nothing else', function (): void {
    $brand = $this->withBrand();
    [$plan] = planAuthScene($brand);
    [$operator, $viewer] = seatingOperator(['platform.access-admin', 'resources.view-resources']);
    resourcesConsoleSignIn($operator, $viewer);

    $json = app(ActionDispatcher::class)->dispatch(ExportPlan::class, $plan);

    expect($json)->toBe(app(ExportPlan::class)->handle($plan));
});

it('reserves and releases a place through the dispatcher for a holder of book-on-behalf', function (): void {
    $brand = $this->withBrand();
    [, , $place] = planAuthScene($brand);
    [$operator, $desk] = seatingOperator(['platform.access-admin', 'resources.book-on-behalf']);
    resourcesConsoleSignIn($operator, $desk);
    $dispatcher = app(ActionDispatcher::class);

    $booking = $dispatcher->dispatch(ReservePlaceForOperator::class, $place, (string) $desk->getKey());

    expect($booking->state)->toBe(BookingState::Confirmed)
        ->and($booking->holder_type)->toBe(ResourceBooking::HOLDER_OPERATOR);

    $released = $dispatcher->dispatch(ReleaseOperatorReservation::class, $booking);

    expect($released->state)->toBe(BookingState::Released);
});

// --- the row half: a brand user and a sibling brand --------------------------

it('answers 404 when a brand user names a sibling brand\'s plan', function (): void {
    [$operator] = seatingOperator();
    [$a, , , $theirs] = planAuthSiblings($operator->getKey());
    $user = brandConsoleUser($a, ['platform.access-admin', 'resources.manage-plans', 'resources.view-resources']);
    resourcesConsoleSignIn($operator, $user, $a->getKey());
    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->dispatch(UnpublishPlan::class, $theirs))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $dispatcher->dispatch(ExportPlan::class, $theirs))->toThrow(ModelNotFoundException::class);
});

it('refuses CreatePlan for a brand outside the console scope', function (): void {
    [$operator] = seatingOperator();
    [$a, $b, , , $eventB] = planAuthSiblings($operator->getKey());
    $user = brandConsoleUser($a, ['platform.access-admin', 'resources.manage-plans']);
    resourcesConsoleSignIn($operator, $user, $a->getKey());
    $data = PlanData::validateAndCreate(['eventId' => $eventB, 'name' => 'Leak', 'floorLabel' => null, 'widthMm' => 1000, 'heightMm' => 1000]);

    expect(fn () => app(ActionDispatcher::class)->dispatch(CreatePlan::class, $b->getKey(), $data, (string) $user->getKey()))
        ->toThrow(AuthorizationDenied::class)
        ->and(Plan::withoutBrandScope()->where('name', 'Leak')->exists())->toBeFalse();
});

it('lets a system actor pass the row rule without a console scope', function (): void {
    $brand = $this->withBrand();
    [$plan] = planAuthScene($brand);

    $json = app(ActionDispatcher::class)->as(Actor::system('resources:test'))->dispatch(ExportPlan::class, $plan);

    expect($json)->toBe(app(ExportPlan::class)->handle($plan));
});

// --- the two console Queries -------------------------------------------------

it('narrows PlansAdminQuery to the console scope of a brand user', function (): void {
    [$operator] = seatingOperator();
    [$a, $b] = planAuthSiblings($operator->getKey());
    $user = brandConsoleUser($a, ['platform.access-admin', 'resources.manage-plans']);
    resourcesConsoleSignIn($operator, $user, $a->getKey());

    $names = app(ActionDispatcher::class)->query(PlansAdminQuery::class, [$a->getKey(), $b->getKey()])->pluck('name')->all();

    expect($names)->toBe(['Mine']);
});

it('refuses PlansAdminQuery without manage-plans, logged', function (): void {
    [$operator] = seatingOperator();
    [$a] = planAuthSiblings($operator->getKey());
    $viewer = brandConsoleUser($a, ['platform.access-admin', 'resources.view-resources']);
    resourcesConsoleSignIn($operator, $viewer, $a->getKey());
    Log::spy();

    expect(fn () => app(ActionDispatcher::class)->query(PlansAdminQuery::class, [$a->getKey()]))->toThrow(AuthorizationDenied::class);

    assertAuthorizationDeniedLogged(PlansAdminQuery::class);
});

it('reads PlanForExportQuery with view-resources', function (): void {
    [$operator] = seatingOperator();
    [$a, , $mine] = planAuthSiblings($operator->getKey());
    $viewer = brandConsoleUser($a, ['platform.access-admin', 'resources.view-resources']);
    resourcesConsoleSignIn($operator, $viewer, $a->getKey());

    expect(app(ActionDispatcher::class)->query(PlanForExportQuery::class, [$a->getKey()])->whereKey($mine->getKey())->exists())->toBeTrue();
});

it('refuses PlanForExportQuery to a planner without view-resources, logged', function (): void {
    [$operator] = seatingOperator();
    [$a] = planAuthSiblings($operator->getKey());
    $planner = brandConsoleUser($a, ['platform.access-admin', 'resources.manage-plans']);
    resourcesConsoleSignIn($operator, $planner, $a->getKey());
    Log::spy();

    expect(fn () => app(ActionDispatcher::class)->query(PlanForExportQuery::class, [$a->getKey()]))->toThrow(AuthorizationDenied::class);

    assertAuthorizationDeniedLogged(PlanForExportQuery::class);
});

it('names PlansAdminQuery on the "Seating plans" entry, visible with manage-plans and hidden without', function (): void {
    $this->withBrand();
    [$operator, $planner] = seatingOperator(['platform.access-admin', 'resources.manage-plans']);
    $items = (new ReflectionProperty(NavigationRegistry::class, 'items'))->getValue(app(NavigationRegistry::class));
    $entry = collect($items)->first(fn (NavigationItem $item): bool => $item->module === 'resources' && $item->url === '/admin/plans');

    expect($entry->query)->toBe(PlansAdminQuery::class)
        ->and($entry->permission)->toBeNull();

    resourcesConsoleSignIn($operator, $planner, resolveScope: false);
    expect(app(ActionDispatcher::class)->canQuery($entry->query))->toBeTrue();

    resourcesConsoleSignIn($operator, User::factory()->create(), resolveScope: false);
    expect(app(ActionDispatcher::class)->canQuery($entry->query))->toBeFalse();
});

// --- the pages: R14, §5 #4 ---------------------------------------------------

it('lets a viewer download a plan (R14, #385)', function (): void {
    $brand = $this->withBrand();
    $plan = Plan::factory()->create(['event_id' => seatingEventWindow($brand), 'name' => 'Hall V']);
    [, $viewer] = seatingOperator(['platform.access-admin', 'resources.view-resources']);

    $this->actingAs($viewer)
        ->get('http://admin.seating.test/admin/plans/'.$plan->getKey().'/export')
        ->assertOk()
        ->assertDownload('hall-v.json');
});

it('refuses the download to a planner without view-resources, for a known and an unknown plan alike', function (): void {
    $brand = $this->withBrand();
    $plan = Plan::factory()->create(['event_id' => seatingEventWindow($brand)]);
    [, $planner] = seatingOperator(['platform.access-admin', 'resources.manage-plans']);

    $this->actingAs($planner)->get('http://admin.seating.test/admin/plans/'.$plan->getKey().'/export')->assertForbidden();
    $this->actingAs($planner)->get('http://admin.seating.test/admin/plans/'.(string) Str::ulid().'/export')->assertForbidden();
});

it('answers 403 to book-on-behalf without manage-plans when reserving (the plan Query comes first)', function (): void {
    $brand = $this->withBrand();
    [$plan, , $place] = planAuthScene($brand);
    [, $desk] = seatingOperator(['platform.access-admin', 'resources.book-on-behalf']);

    $this->actingAs($desk)
        ->post('http://admin.seating.test/admin/plans/'.$plan->getKey().'/places/'.$place->getKey().'/reserve')
        ->assertForbidden();

    expect(ResourceBooking::withoutBrandScope()->count())->toBe(0);
});

it('answers 404 to a planner reserving on an unknown plan', function (): void {
    $this->withBrand();
    [, $planner] = seatingOperator(['platform.access-admin', 'resources.manage-plans']);
    $ulid = (string) Str::ulid();

    $this->actingAs($planner)
        ->post("http://admin.seating.test/admin/plans/{$ulid}/places/{$ulid}/reserve")
        ->assertNotFound();
});

it('answers 403 to a planner without book-on-behalf who reserves an unknown place of a known plan', function (): void {
    $brand = $this->withBrand();
    [$plan] = planAuthScene($brand);
    [, $planner] = seatingOperator(['platform.access-admin', 'resources.manage-plans']);
    $ulid = (string) Str::ulid();

    $this->actingAs($planner)
        ->post('http://admin.seating.test/admin/plans/'.$plan->getKey().'/places/'.$ulid.'/reserve')
        ->assertForbidden();
});

it('answers 403 to a planner without book-on-behalf who unreserves a place that carries no reservation', function (): void {
    $brand = $this->withBrand();
    [$plan, , $place] = planAuthScene($brand);
    [, $planner] = seatingOperator(['platform.access-admin', 'resources.manage-plans']);

    $this->actingAs($planner)
        ->delete('http://admin.seating.test/admin/plans/'.$plan->getKey().'/places/'.$place->getKey().'/reserve')
        ->assertForbidden();
});

it('offers no reserve button to a planner without book-on-behalf', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $category = ResourceType::factory()->forEvent($eventId)->create();
    [, $planner] = seatingEditorOperator(['platform.access-admin', 'resources.manage-plans'], brand: $brand);
    [$plan] = seatingEditorPlan($brand, $eventId, $category);

    $this->actingAs($planner)
        ->get("http://admin.seating-editor.test/admin/plans/{$plan->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('editor.canReserve', false));
});

it('refuses the upload and the create to a role without manage-plans before validating the body', function (): void {
    $this->withBrand();
    [, $viewer] = seatingOperator(['platform.access-admin', 'resources.view-resources']);

    $this->actingAs($viewer)->post('http://admin.seating.test/admin/plans', [])->assertForbidden();
    $this->actingAs($viewer)->post('http://admin.seating.test/admin/plans/upload', [])->assertForbidden();
});

// --- ImportPlan::$fitCanvas --------------------------------------------------

/**
 * The canvas rule the controller and `ImportPlanDocument` used to carry.
 *
 * @return array{0: int, 1: int}
 */
function planAuthFittedCanvas(Plan $plan): array
{
    $bounds = (new PlanGeometry($plan->refresh()->document))->bounds();

    return [
        max(1000, (int) (ceil($bounds->maxX / 1000) * 1000) + 1000),
        max(1000, (int) (ceil($bounds->maxY / 1000) * 1000) + 1000),
    ];
}

it('grows the canvas to the document bounds only when ImportPlan is asked to', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $kept = seatingPlan($eventId, ['name' => 'Kept', 'width_mm' => 1000, 'height_mm' => 1000]);
    $fitted = seatingPlan($eventId, ['name' => 'Fitted', 'width_mm' => 1000, 'height_mm' => 1000]);
    // One document per plan: SavePlan refuses element ids that already live under another plan.
    $keptDocument = seatingPlanDocument($type->id, 3);
    $fittedDocument = seatingPlanDocument($type->id, 3);

    app(ImportPlan::class)->handle($kept, $keptDocument, null);
    app(ImportPlan::class)->handle($fitted, $fittedDocument, null, [], true);

    [$width, $height] = planAuthFittedCanvas($fitted);

    expect($kept->refresh()->width_mm)->toBe(1000)
        ->and($kept->height_mm)->toBe(1000)
        ->and($fitted->refresh()->width_mm)->toBe($width)
        ->and($fitted->height_mm)->toBe($height)
        ->and($width)->toBeGreaterThan(1000);
});

it('fits the canvas of a console upload and of a token-API import', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    [, $admin] = seatingOperator();
    $type = ResourceType::factory()->forEvent($eventId)->create(['slug' => 'standard']);
    // Separate documents: the second import would carry the first plan's element ids.
    $uploadDocument = seatingPlanDocument($type->getKey(), places: 3);
    $apiDocument = seatingPlanDocument($type->getKey(), places: 3);

    $this->actingAs($admin)
        ->post('http://admin.seating.test/admin/plans/upload', [
            'brand_id' => $brand->getKey(),
            'eventId' => $eventId,
            'name' => 'Uploaded',
            'file' => UploadedFile::fake()->createWithContent('hall.json', (string) json_encode($uploadDocument)),
        ])
        ->assertSessionHasNoErrors();

    $uploaded = Plan::withoutBrandScope()->where('name', 'Uploaded')->sole();

    expect([$uploaded->width_mm, $uploaded->height_mm])->toBe(planAuthFittedCanvas($uploaded));

    $imported = app(ActionDispatcher::class)->as(Actor::system('resources:test'))->dispatch(
        ImportPlanDocument::class,
        $brand->getKey(),
        $eventId,
        'Imported',
        $apiDocument,
        [$type->getKey() => 'standard'],
    );

    expect([$imported->width_mm, $imported->height_mm])->toBe(planAuthFittedCanvas($imported));
});

// --- the export command's actor ----------------------------------------------

it('prints the canonical document with nobody signed in, dispatching under resources:plan-export', function (): void {
    $brand = $this->withBrand();
    [$plan] = planAuthScene($brand);

    expect(Artisan::call('resources:plan-export', ['plan' => $plan->getKey()]))->toBe(0)
        ->and(Artisan::output())->toBe(app(ExportPlan::class)->handle($plan))
        ->and(file_get_contents(base_path('app-modules/resources/src/Console/PlanExportCommand.php')))
        ->toContain("Actor::system('resources:plan-export')");
});
