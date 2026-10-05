<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Sponsoring\Actions\CreateSponsor;
use Konventix\Sponsoring\Actions\DeleteSponsor;
use Konventix\Sponsoring\Actions\SyncEventSponsors;
use Konventix\Sponsoring\Actions\UpdateSponsor;
use Konventix\Sponsoring\Models\EventSummary;
use Konventix\Sponsoring\Models\Sponsor;
use Konventix\Sponsoring\Queries\BrandSponsorsQuery;
use Konventix\Sponsoring\Queries\EventSummariesQuery;
use Konventix\Sponsoring\Queries\PageEditorSponsorsQuery;
use Konventix\Sponsoring\Queries\SponsorsQuery;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0015 for Sponsoring (spec Part D): one denial test per Action — refused
 * without the capability, audited, nothing written — then the row half and the
 * Queries. The console behaviour itself stays pinned by SponsorConsoleTest,
 * EventSponsorsConsoleTest and SponsorChoicesTest.
 */
beforeEach(function (): void {
    Storage::fake('media');
});

it('refuses CreateSponsor without ManageSponsors, audited', function (): void {
    $brand = $this->withBrand();

    sponsoringAssertDenied(CreateSponsor::class, (string) $brand->getKey(), sponsoringInput(sponsoringLogo($brand)));

    expect(Sponsor::withoutBrandScope()->count())->toBe(0);
});

it('refuses UpdateSponsor without ManageSponsors, audited', function (): void {
    $brand = $this->withBrand();
    $sponsor = Sponsor::factory()->create(['name' => 'Before']);

    sponsoringAssertDenied(UpdateSponsor::class, $sponsor, sponsoringInput(sponsoringLogo($brand), ['name' => 'After']));

    expect($sponsor->fresh()->name)->toBe('Before');
});

it('refuses DeleteSponsor without ManageSponsors, audited', function (): void {
    $this->withBrand();
    $sponsor = Sponsor::factory()->create();

    sponsoringAssertDenied(DeleteSponsor::class, $sponsor);

    expect(Sponsor::withoutBrandScope()->whereKey($sponsor->id)->exists())->toBeTrue();
});

it('refuses SyncEventSponsors without SelectEventSponsors, audited', function (): void {
    $brand = $this->withBrand();
    $summary = EventSummary::query()->where('event_id', sponsoringEvent($brand))->firstOrFail();
    $sponsor = Sponsor::factory()->create();

    sponsoringAssertDenied(SyncEventSponsors::class, $summary, [$sponsor->id]);

    expect(sponsoringSelectionOf($summary->event_id))->toBe([]);
});

it('lets a person with the capability act only inside a resolved console scope of a brand that runs Sponsoring', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $summary = EventSummary::query()->where('event_id', sponsoringEvent($brand))->firstOrFail();
    $sponsor = Sponsor::factory()->create();
    [$operator, $admin] = sponsoringConsoleOperator($brand);

    // The operator's team is the one the console middleware would set.
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();
    $this->actingAs($admin->fresh());

    // The capability is held, but no console request resolved a scope: refused.
    expect(fn () => app(ActionDispatcher::class)->dispatch(SyncEventSponsors::class, $summary, [$sponsor->id]))
        ->toThrow(AuthorizationDenied::class);
    expect(sponsoringSelectionOf($summary->event_id))->toBe([]);

    app(ConsoleScope::class)->resolve($operator, $admin);

    app(ActionDispatcher::class)->dispatch(SyncEventSponsors::class, $summary, [$sponsor->id]);

    expect(sponsoringSelectionOf($summary->event_id))->toBe([$sponsor->id]);
});

it('refuses a person who holds the capability when the brand has Sponsoring off', function (): void {
    $brand = $this->withBrand();
    $summary = EventSummary::query()->where('event_id', sponsoringEvent($brand))->firstOrFail();
    $sponsor = Sponsor::factory()->create();
    [$operator, $admin] = sponsoringConsoleOperator($brand);

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();
    $this->actingAs($admin->fresh());
    app(ConsoleScope::class)->resolve($operator, $admin);

    // Capability held, scope resolved, module never switched on (ADR-0003).
    expect(fn () => app(ActionDispatcher::class)->dispatch(SyncEventSponsors::class, $summary, [$sponsor->id]))
        ->toThrow(AuthorizationDenied::class);
    expect(sponsoringSelectionOf($summary->event_id))->toBe([]);

    $this->activateModule('sponsoring', $brand);

    app(ActionDispatcher::class)->dispatch(SyncEventSponsors::class, $summary, [$sponsor->id]);

    expect(sponsoringSelectionOf($summary->event_id))->toBe([$sponsor->id]);
});

it('refuses CreateSponsor for a brand outside the person\'s console scope', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $logo = sponsoringLogo($brand);
    [$operator, $admin] = sponsoringConsoleOperator($brand);

    // A brand of another operator: not the person's to write to.
    $foreign = Brand::factory()->for(Operator::factory()->create())->create();
    $this->activateModule('sponsoring', $foreign);
    $this->withBrand($brand);

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();
    $this->actingAs($admin->fresh());
    app(ConsoleScope::class)->resolve($operator, $admin);

    expect(fn () => app(ActionDispatcher::class)->dispatch(CreateSponsor::class, (string) $foreign->getKey(), sponsoringInput($logo)))
        ->toThrow(AuthorizationDenied::class);
    expect(Sponsor::withoutBrandScope()->count())->toBe(0);

    // Their own brand is fine: the refusal above was the scope.
    app(ActionDispatcher::class)->dispatch(CreateSponsor::class, (string) $brand->getKey(), sponsoringInput($logo));

    expect(Sponsor::withoutBrandScope()->count())->toBe(1);
});

it('lets a system actor through the row rule', function (): void {
    $brand = $this->withBrand();
    $summary = EventSummary::query()->where('event_id', sponsoringEvent($brand))->firstOrFail();
    $sponsor = Sponsor::factory()->create();

    app(ActionDispatcher::class)->as(Actor::system('sponsoring:test'))->dispatch(SyncEventSponsors::class, $summary, [$sponsor->id]);

    expect(sponsoringSelectionOf($summary->event_id))->toBe([$sponsor->id]);
});

it('asks every console Query for its own capability', function (): void {
    $brand = $this->withBrand();
    $this->actingAs(User::factory()->create());
    $dispatcher = app(ActionDispatcher::class);

    foreach ([
        [SponsorsQuery::class, [$brand->getKey()]],
        [PageEditorSponsorsQuery::class, [$brand->getKey()]],
        [EventSummariesQuery::class, [$brand->getKey()]],
        [BrandSponsorsQuery::class, $brand->getKey()],
    ] as [$query, $argument]) {
        expect(fn () => $dispatcher->query($query, $argument))->toThrow(AuthorizationDenied::class);
    }
});

it('narrows the sponsor Query to the brands it is given', function (): void {
    $home = $this->withBrand();
    Sponsor::factory()->create(['name' => 'Mine']);

    $system = app(ActionDispatcher::class)->as(Actor::system('sponsoring:test'));

    expect($system->query(SponsorsQuery::class, [$home->getKey()])->pluck('name')->all())->toBe(['Mine'])
        ->and($system->query(SponsorsQuery::class, [])->count())->toBe(0);
});
