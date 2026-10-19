<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One sign-in provider as a page may offer it (#533): the effective
 * switches for the request's brand (the operator's on the console host),
 * availability included. The login page renders `login`, Linked accounts
 * renders `link`; `signup` rides on `login` (rule 1).
 */
#[TypeScript]
final class ProviderOfferData extends Data
{
    public function __construct(
        public readonly string $provider,
        public readonly string $label,
        public readonly bool $signup,
        public readonly bool $login,
        public readonly bool $link,
    ) {}
}
