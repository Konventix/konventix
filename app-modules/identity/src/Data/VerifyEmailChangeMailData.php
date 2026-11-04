<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Typed payload for `identity.verify-email-change` (#648): the confirmation
 * link for an account that has had a confirmed address before
 * (`User::hasConfirmedAnAddressBefore()`), so the address waiting for it is a
 * changed one, not a new account's. Same signed link as
 * `VerifyEmailMailData` (`Mail\AuthMailer::sendVerification()` picks the
 * key); `brandName` names the account the change belongs to, because the
 * mail may land in an inbox that has never heard from this brand.
 */
#[TypeScript]
final class VerifyEmailChangeMailData extends Data
{
    public function __construct(
        public readonly string $verifyUrl,
        public readonly int $validMinutes,
        public readonly string $brandName,
    ) {}
}
