<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Search\TicketFootprintSource;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * #800: the account page's tickets line is the cross-event attendee search's
 * Query, narrowed to the holder; null (no line) without its capability.
 */
function ticketFootprintViewer(array $permissions): array
{
    [$operator, $admin] = identityConsoleAdmin($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'tf-'.Str::lower(Str::random(6))]);
    identityConsoleSignIn($operator, $admin);

    return [$admin, $brand];
}

it('counts the tickets an account holds inside the given brands', function (): void {
    [$admin, $brand] = ticketFootprintViewer(['platform.access-admin', 'admission.check-in-attendees']);
    $person = User::factory()->create();
    $other = User::factory()->create();

    app(BrandContext::class)->set($brand);
    Admission::factory()->count(2)->create(['holder_user_id' => $person->getKey()]);
    Admission::factory()->create(['holder_user_id' => $other->getKey()]);

    $source = new TicketFootprintSource;

    expect($source->count(Actor::fromPrincipal($admin), (string) $person->getKey(), app(ConsoleScope::class)->brandIds()))->toBe(2)
        ->and($source->count(Actor::fromPrincipal($admin), (string) $person->getKey(), []))->toBe(0);
});

it('answers null without the check-in capability', function (): void {
    [$admin, $brand] = ticketFootprintViewer(['platform.access-admin']);

    expect((new TicketFootprintSource)->count(Actor::fromPrincipal($admin), (string) Str::ulid(), [(string) $brand->getKey()]))->toBeNull();
});
