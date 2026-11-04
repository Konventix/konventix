<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions\Imports;

use BackedEnum;
use Illuminate\Validation\ValidationException;
use Konventix\Identity\Data\Imports\ImportAccountData;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\PlaceholderEmail;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Imports\BatchItemResult;
use Konventix\Platform\Models\Brand;

/**
 * One external account into Konventix (spec §5.2): the bcrypt hash as is,
 * the e-mail lowercased (Fortify matches lowercased input exactly), a
 * placeholder address for Steam-only accounts (#293), locale left to the
 * brand, UserRegistered for the projections. Dates come from the ambient
 * ImportClock the controller sets per item (`created_at`, verification,
 * membership, Steam link); only an explicit `firstSeenAt` / `linkedAt`
 * differs. A non-empty `roles` needs `platform.manage-roles` on top of
 * `platform.import-data`. Runs in the api-import group, so no mail is queued.
 *
 * DryRunSafe: LinkSocialIdentity and AssignRoleToUser only write rows and
 * fire synchronous events whose listeners are read-model projections.
 */
final class ImportAccount implements AuthorizingAction, DryRunSafe
{
    public const string ENTITY = 'identity.account';

    public static function capability(): BackedEnum
    {
        return Permission::ImportData;
    }

    public function handle(Brand $brand, string $source, ImportAccountData $data, int $index): BatchItemResult
    {
        $this->guardHashCost($data->passwordHash);
        app(AssignImportedAccountRoles::class)->guard($data->roles);

        $claim = app(ExternalReferences::class)->claim(
            $source, self::ENTITY, $data->reference, (string) $brand->getKey(),
            fn (): string => $this->create($brand, $data),
        );

        return $claim->created
            ? BatchItemResult::created($index, $claim->id, $data->reference)
            : BatchItemResult::existing($index, $claim->id, $data->reference);
    }

    private function create(Brand $brand, ImportAccountData $data): string
    {
        $isPlaceholder = $data->email === null;
        $email = $isPlaceholder
            ? PlaceholderEmail::forSteam((string) ($data->steam['providerUserId'] ?? $data->reference))
            : mb_strtolower(trim($data->email));

        if (User::query()->where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => 'An account with this e-mail exists without this reference; register it with platform:register-external-references.']);
        }

        if (User::query()->whereRaw('lower(username) = ?', [mb_strtolower($data->username)])->exists()) {
            throw ValidationException::withMessages(['username' => "The username {$data->username} is already taken by an account without this reference; register it with platform:register-external-references."]);
        }

        $user = User::query()->create([
            'name' => $data->name,
            'username' => $data->username,
            'email' => $email,
            'password' => $data->passwordHash,
            'locale' => null,
        ]);
        // `saveQuietly()` skips `User::booted()`'s hook, so the first
        // confirmation is stamped here as well (#648): an imported account
        // whose address was confirmed at the source counts as confirmed
        // before, and a later address change reads as one.
        $verifiedAt = $isPlaceholder ? null : $data->createdAt->utc();
        $user->forceFill([
            'email_verified_at' => $verifiedAt,
            'email_first_verified_at' => $verifiedAt,
        ])->saveQuietly();

        // Without this row RecordBrandMembership would stamp now() at the
        // first login and announce a first contact that never happened (ADR-0054).
        BrandMembership::query()->firstOrCreate(
            ['user_id' => $user->getKey()],
            ['first_seen_at' => ($data->firstSeenAt ?? $data->createdAt)->utc()],
        );

        if ($data->steam !== null) {
            app(LinkImportedSocialIdentity::class)->attach($user, $data->steam, $data->createdAt);
        }

        event(new UserRegistered(
            userId: (string) $user->getKey(),
            brandId: (string) $brand->getKey(),
            email: $user->email,
            displayName: $user->name,
            username: $user->username,
            locale: null,
            registeredAt: $data->createdAt->toIso8601String(),
        ));

        app(AssignImportedAccountRoles::class)->assign($brand, (string) $user->getKey(), $data->roles);

        return (string) $user->getKey();
    }

    private function guardHashCost(?string $hash): void
    {
        if ($hash === null) {
            return;
        }

        $cost = (int) substr($hash, 4, 2);

        if ($cost > (int) config('hashing.bcrypt.rounds')) {
            throw ValidationException::withMessages(['passwordHash' => "bcrypt cost {$cost} exceeds hashing.bcrypt.rounds; Laravel's hashed cast would re-hash it."]);
        }
    }
}
