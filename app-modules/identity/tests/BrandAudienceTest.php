<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Contracts\BrandAudience;
use Konventix\Platform\Models\Brand;

/**
 * Identity answers Messaging's `BrandAudience` (#354): every active account
 * with a membership of the brand, each once. Placeholder accounts stay in —
 * Messaging refuses their mail channel itself. `brandAudience*` helper
 * names are scoped to this file (.ai/rules/tests.md).
 */
function brandAudienceOf(Brand $brand): array
{
    $ids = [];

    foreach (app(BrandAudience::class)->memberIdsOf($brand->getKey()) as $id) {
        $ids[] = $id;
    }

    return $ids;
}

function brandAudienceMember(User $user): User
{
    BrandMembership::factory()->create(['user_id' => $user->getKey()]);

    return $user;
}

it('answers every active member of the brand once, placeholder included', function (): void {
    $brand = $this->withBrand();

    $erika = brandAudienceMember(User::factory()->create(['email' => 'erika@example.test']));
    $max = brandAudienceMember(User::factory()->create(['email' => 'max@example.test']));
    $placeholder = brandAudienceMember(User::factory()->create(['email' => 'steam-76561198000000354@pending.invalid']));

    // Three members, one membership each: three ids, sorted by user id.
    $expected = collect([$erika, $max, $placeholder])
        ->map(fn (User $user): string => (string) $user->getKey())
        ->sort()
        ->values()
        ->all();

    expect(brandAudienceOf($brand))->toBe($expected);
});

it('leaves out locked, anonymized and merged accounts', function (): void {
    $brand = $this->withBrand();

    $active = brandAudienceMember(User::factory()->create());
    brandAudienceMember(User::factory()->locked()->create());
    brandAudienceMember(User::factory()->merged()->create());
    $anonymized = brandAudienceMember(User::factory()->create());
    $anonymized->forceFill(['state' => AccountState::Anonymized])->save();

    // Four memberships, three of them on accounts that are not active.
    expect(brandAudienceOf($brand))->toBe([(string) $active->getKey()]);
});

it('leaves out members of another brand only', function (): void {
    $brand = $this->withBrand();
    $both = brandAudienceMember(User::factory()->create());
    $ours = brandAudienceMember(User::factory()->create());

    $other = Brand::factory()->create();
    $this->withBrand($other);
    brandAudienceMember($both);
    $theirs = brandAudienceMember(User::factory()->create());

    // Our brand: the two with a membership here — the dual member once.
    expect(brandAudienceOf($brand))
        ->toBe(collect([$both, $ours])->map(fn (User $user): string => (string) $user->getKey())->sort()->values()->all())
        // Theirs: the dual member and their own, never ours alone.
        ->and(brandAudienceOf($other))
        ->toBe(collect([$both, $theirs])->map(fn (User $user): string => (string) $user->getKey())->sort()->values()->all());
});

it('narrows a list of ids to the brand\'s active members', function (): void {
    $brand = $this->withBrand();

    $active = brandAudienceMember(User::factory()->create());
    $locked = brandAudienceMember(User::factory()->locked()->create());
    $merged = brandAudienceMember(User::factory()->merged()->create());

    $other = Brand::factory()->create();
    $this->withBrand($other);
    $theirs = brandAudienceMember(User::factory()->create());
    $this->withBrand($brand);

    $nobody = (string) Str::ulid();

    // Five candidates plus the active member a second time: the locked and
    // merged members are not active, `theirs` has no membership here and
    // `nobody` has no account at all — one id stays, once.
    $narrowed = app(BrandAudience::class)->activeMembersAmong($brand->getKey(), [
        (string) $active->getKey(),
        (string) $locked->getKey(),
        (string) $merged->getKey(),
        (string) $theirs->getKey(),
        $nobody,
        (string) $active->getKey(),
    ]);

    expect($narrowed)->toBe([(string) $active->getKey()]);
});

it('answers nothing for an empty list', function (): void {
    $brand = $this->withBrand();
    brandAudienceMember(User::factory()->create());

    expect(app(BrandAudience::class)->activeMembersAmong($brand->getKey(), []))->toBe([]);
});
