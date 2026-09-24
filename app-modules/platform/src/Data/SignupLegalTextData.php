<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One legal text a signup must agree to (#350): what the page needs to show
 * one checkbox and link the text, and nothing that would teach Identity
 * what a policy is.
 */
#[TypeScript]
final class SignupLegalTextData extends Data
{
    public function __construct(
        /** The policy version's ULID — what the checkbox posts back. */
        public readonly string $id,
        public readonly string $name,
        public readonly string $slug,
        /** Root-relative: a brand answers on several domains (ADR-0001). */
        public readonly string $url,
    ) {}
}
