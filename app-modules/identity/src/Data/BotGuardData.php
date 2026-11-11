<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What a sign-up form needs for its invisible guard (#767, D-BOT-02): the
 * signed time stamp issued with the page and the names of the two hidden
 * fields. The page prop is null while the guard is switched off.
 */
#[TypeScript]
final class BotGuardData extends Data
{
    public function __construct(
        /** The signed time stamp, sent back unchanged. */
        public readonly string $stamp,
        /** Name of the hidden field a person never fills. */
        public readonly string $honeypot,
        /** Name of the hidden field that carries the stamp. */
        public readonly string $stampField,
    ) {}
}
