<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Registration\Models\Quota;
use Konventix\Resources\Actions\UnpublishPlan;
use Konventix\Resources\Events\PlaceSupplyChanged;
use Konventix\Resources\Events\PlanSaved;
use Konventix\Resources\Events\PlanUnpublished;

/**
 * ADR-0015 step 3, R13 and #385: every event this module raises after commit
 * goes through Platform's `AfterCommit`, so a listener sees the brand and the
 * audit sees the actor that raised it.
 */
it('has no hand-rolled DB::afterCommit left in the module', function (): void {
    $offenders = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app-modules/resources/src'))) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), 'DB::afterCommit')) {
            $offenders[] = str_replace(base_path().'/', '', $file->getPathname());
        }
    }

    expect($offenders)->toBe([]);
});

it('delivers PlanSaved as the system actor that saved, under the brand that was ambient (#385)', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);
    $seen = [];
    Event::listen(PlanSaved::class, function () use (&$seen): void {
        $seen[] = [app(ActorContext::class)->current()?->id, app(BrandContext::class)->id()];
    });

    DB::transaction(function () use ($brand, $plan, $type): void {
        app(ActorContext::class)->runAs(Actor::system('resources:plan-import'), function () use ($brand, $plan, $type): void {
            app(BrandContext::class)->withBrand($brand, fn () => seatingSave($plan, seatingDocument([seatingPlace($type->id, 'A-01')])));
        });

        // The caller's own blocks are over before the outer commit.
        app(BrandContext::class)->forget();
    });

    expect($seen)->toBe([['resources:plan-import', $brand->id]])
        ->and(app(ActorContext::class)->current())->toBeNull();
});

it('delivers PlanUnpublished as the actor that unpublished, under the brand that was ambient', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $type = seatingCategory($eventId);
    ['plan' => $plan] = seatingPublishedPlan($eventId, $type, 1);
    $seen = [];
    Event::listen(PlanUnpublished::class, function () use (&$seen): void {
        $seen[] = [app(ActorContext::class)->current()?->id, app(BrandContext::class)->id()];
    });

    DB::transaction(function () use ($brand, $plan): void {
        app(ActorContext::class)->runAs(Actor::system('resources:plan-unpublish-probe'), function () use ($brand, $plan): void {
            app(BrandContext::class)->withBrand($brand, fn () => app(UnpublishPlan::class)->handle($plan));
        });

        app(BrandContext::class)->forget();
    });

    expect($seen)->toBe([['resources:plan-unpublish-probe', $brand->id]]);
});

it('delivers PlaceSupplyChanged to Registration\'s quota adjust under the brand, after the caller forgot it', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $category = seatingCategory($eventId);
    $quota = Quota::factory()->withCapacity(5)->create(['resource_type_id' => $category->id]);
    $plan = seatingPlan($eventId);
    $placeId = (string) Str::ulid();
    seatingSave($plan, seatingDocument([seatingPlace($category->id, 'A-01', ['id' => $placeId])]));
    $seen = [];
    Event::listen(PlaceSupplyChanged::class, function () use (&$seen): void {
        $seen[] = [app(ActorContext::class)->current()?->id, app(BrandContext::class)->id()];
    });

    DB::transaction(function () use ($brand, $plan, $category, $placeId): void {
        app(ActorContext::class)->runAs(Actor::system('resources:plan-import'), function () use ($brand, $plan, $category, $placeId): void {
            app(BrandContext::class)->withBrand($brand, fn () => seatingSave($plan, seatingDocument([
                seatingPlace($category->id, 'A-01', ['id' => $placeId, 'blocked' => true]),
            ])));
        });

        // The caller's own blocks are over before the outer commit: only AfterCommit still knows the brand.
        app(BrandContext::class)->forget();
    });

    // A listener of another module (Registration's quota adjust) saw the brand and the actor and consumed the unit.
    expect($seen)->toBe([['resources:plan-import', $brand->id]])
        ->and($quota->refresh()->consumed)->toBe(1);
});
