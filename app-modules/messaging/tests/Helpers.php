<?php

declare(strict_types=1);

use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;

/*
|--------------------------------------------------------------------------
| Messaging test helpers
|--------------------------------------------------------------------------
|
| Loaded once per process from tests/Pest.php. Under `--parallel` each worker
| loads only the test files it was handed, so a helper that more than one
| file calls has to live here rather than in a `*Test.php` (.ai/rules/tests.md).
| Names are process-global across every module.
|
*/

/**
 * A member of `$brandId` an announcement wave reaches (#354): the account
 * (created, or `$user` reused for a second brand), a membership stamped with
 * the brand explicitly — the ambient brand may be another one — and the
 * `UserRegistered` projection Messaging's recipient read model is filled
 * from. Returns the user id. Shared by AnnouncementWaveTest, MailQuotaTest,
 * IntentEventListenersTest and the wave summary's tests.
 */
function announcementWaveMember(string $brandId, string $email, ?string $locale, ?User $user = null): string
{
    $user ??= User::factory()->create(['email' => $email, 'locale' => $locale]);

    $membership = new BrandMembership(['user_id' => $user->getKey(), 'first_seen_at' => now()]);
    $membership->forceFill(['brand_id' => $brandId])->save();

    event(new UserRegistered(
        userId: (string) $user->getKey(),
        brandId: $brandId,
        email: $user->email,
        displayName: $user->name,
        username: $user->username,
        locale: $user->locale,
        registeredAt: now()->toIso8601String(),
    ));

    return (string) $user->getKey();
}
