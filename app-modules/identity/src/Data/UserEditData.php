<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\Models\User;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The account the console's account page opens with. A null `locale` follows
 * the brand's language (ADR-0068 section 4); `mergedInto` names the surviving
 * account of a merged one.
 */
#[TypeScript]
final class UserEditData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $username,
        public readonly string $email,
        public readonly ?string $locale,
        public readonly ?string $timezone,
        public readonly string $state,
        public readonly bool $verified,
        public readonly ?string $emailUndeliverableAt,
        public readonly ?string $emailUndeliverableReason,
        public readonly bool $twoFactor,
        public readonly ?string $createdAt,
        public readonly ?UserMergedIntoData $mergedInto,
    ) {}

    public static function ofUser(User $account, ?User $mergedInto): self
    {
        return new self(
            (string) $account->getKey(),
            $account->name,
            $account->username,
            $account->email,
            $account->locale,
            $account->timezone,
            $account->state->value,
            $account->hasVerifiedEmail(),
            $account->email_undeliverable_at?->toIso8601String(),
            $account->email_undeliverable_reason,
            $account->two_factor_confirmed_at !== null,
            $account->created_at?->toDateString(),
            $mergedInto === null ? null : new UserMergedIntoData((string) $mergedInto->getKey(), $mergedInto->email),
        );
    }
}
