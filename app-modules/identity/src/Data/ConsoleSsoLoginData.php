<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The single sign-on block of the console login page (#534, spec §6.3):
 * present only on the operator host while console sign-in is on.
 */
#[TypeScript]
final class ConsoleSsoLoginData extends Data
{
    public function __construct(
        /** "Mit <label> einloggen". */
        public readonly string $buttonLabel,
        /** The password form is for the break-glass accounts only ("Notfallzugang"). */
        public readonly bool $ssoOnly,
        /** Whether the provider's discovery resolves right now (spec §6.2). */
        public readonly bool $available,
    ) {}
}
