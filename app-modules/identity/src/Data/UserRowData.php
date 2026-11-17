<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\Models\User;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One account in the console's user list: its state, whether the address is
 * verified or undeliverable, and in how many brands it has a membership.
 */
#[TypeScript]
final class UserRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $username,
        public readonly string $email,
        public readonly string $state,
        public readonly bool $verified,
        public readonly bool $undeliverable,
        public readonly int $brandCount,
    ) {}

    public static function ofUser(User $user, int $brandCount): self
    {
        return new self(
            (string) $user->getKey(),
            $user->name,
            $user->username,
            $user->email,
            $user->state->value,
            $user->hasVerifiedEmail(),
            $user->isEmailUndeliverable(),
            $brandCount,
        );
    }
}
