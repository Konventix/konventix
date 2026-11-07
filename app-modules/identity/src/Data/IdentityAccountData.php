<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\Models\User;
use Spatie\LaravelData\Data;

/**
 * An account as the token API answers it (#742): what the console's user
 * list and account page show, and nothing that signs in. No password hash,
 * no two-factor secret or recovery codes, no remember token, no sessions, no
 * social tokens: `twoFactorEnabled` is only whether a second factor is
 * confirmed. Personal data (name, address): the routes that return it are
 * audited as personal-data reads.
 */
final class IdentityAccountData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $email,
        public readonly ?string $username,
        public readonly string $state,
        public readonly bool $emailVerified,
        public readonly bool $emailUndeliverable,
        public readonly ?string $emailUndeliverableAt,
        public readonly ?string $emailUndeliverableReason,
        public readonly ?string $locale,
        public readonly ?string $timezone,
        public readonly bool $twoFactorEnabled,
        public readonly ?string $createdAt,
    ) {}

    public static function ofModel(User $user): self
    {
        return new self(
            id: (string) $user->getKey(),
            name: $user->name,
            email: $user->email,
            username: $user->username,
            state: $user->state->value,
            emailVerified: $user->hasVerifiedEmail(),
            emailUndeliverable: $user->isEmailUndeliverable(),
            emailUndeliverableAt: $user->email_undeliverable_at?->toIso8601ZuluString(),
            emailUndeliverableReason: $user->email_undeliverable_reason,
            locale: $user->locale,
            timezone: $user->timezone,
            twoFactorEnabled: $user->two_factor_confirmed_at !== null,
            createdAt: $user->created_at?->toIso8601ZuluString(),
        );
    }
}
