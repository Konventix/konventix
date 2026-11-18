<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\Models\User;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * How an account signs in and how well it is secured, read-only, on the
 * console's account page (#800). Facts only: whether a password is set, the
 * two-factor state, the passkeys and, when the installation stores them, the
 * active sessions. Never the password hash, the two-factor secret, the
 * recovery codes or a token.
 */
#[TypeScript]
final class UserSecurityDetailData extends Data
{
    /**
     * @param  list<UserPasskeyLineData>  $passkeys
     * @param  list<UserSessionLineData>  $sessions
     */
    public function __construct(
        public readonly bool $passwordSet,
        public readonly bool $twoFactorEnabled,
        /** A secret was generated but the person never confirmed it. */
        public readonly bool $twoFactorPending,
        #[DataCollectionOf(UserPasskeyLineData::class)]
        public readonly array $passkeys,
        /** False when the session driver stores nothing a list can be read from. */
        public readonly bool $sessionsAvailable,
        #[DataCollectionOf(UserSessionLineData::class)]
        public readonly array $sessions,
    ) {}

    /**
     * @param  list<UserPasskeyLineData>  $passkeys
     * @param  list<UserSessionLineData>  $sessions
     */
    public static function ofUser(User $user, array $passkeys, bool $sessionsAvailable, array $sessions): self
    {
        return new self(
            $user->hasPassword(),
            $user->two_factor_confirmed_at !== null,
            $user->two_factor_secret !== null && $user->two_factor_confirmed_at === null,
            $passkeys,
            $sessionsAvailable,
            $sessions,
        );
    }
}
