<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A live claim link as the ticket manager shows it (#292 §4.4): where it
 * went, until when, and the signed URL — rebuilt by
 * `ClaimLinkUrl::urlFor()` on every render, never stored, so it
 * can be copied again without a round trip.
 */
#[TypeScript]
final class InviteStateData extends Data
{
    public function __construct(
        public readonly ?string $intendedEmail,
        /** ISO 8601 with offset; the page words it in the reader's zone and language (ADR-0088). */
        public readonly string $expiresAt,
        public readonly string $url,
    ) {}
}
