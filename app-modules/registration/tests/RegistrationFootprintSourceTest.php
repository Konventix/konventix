<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Search\RegistrationFootprintSource;

/**
 * #800: the account page's registrations line is the Registrations page's own
 * Query, narrowed to the person; null (no line) without its capability.
 */
function regFootprintViewer(array $permissions): array
{
    [$operator, $admin] = identityConsoleAdmin($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'rf-'.Str::lower(Str::random(6))]);
    identityConsoleSignIn($operator, $admin);

    return [$admin, $brand];
}

it('counts the registrations an account made inside the given brands', function (): void {
    [$admin, $brand] = regFootprintViewer(['platform.access-admin', 'registration.view-registrations']);
    $person = User::factory()->create();
    $other = User::factory()->create();

    app(BrandContext::class)->set($brand);
    Registration::factory()->count(2)->create(['registrant_user_id' => $person->getKey()]);
    Registration::factory()->create(['registrant_user_id' => $other->getKey()]);

    $source = new RegistrationFootprintSource;

    expect($source->count(Actor::fromPrincipal($admin), (string) $person->getKey(), app(ConsoleScope::class)->brandIds()))->toBe(2)
        ->and($source->count(Actor::fromPrincipal($admin), (string) $person->getKey(), []))->toBe(0);
});

it('answers null without the registrations capability', function (): void {
    [$admin, $brand] = regFootprintViewer(['platform.access-admin']);

    expect((new RegistrationFootprintSource)->count(Actor::fromPrincipal($admin), (string) Str::ulid(), [(string) $brand->getKey()]))->toBeNull();
});
