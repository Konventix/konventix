<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Models\PlayCall;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** The last call to play per scope (board design §7.4). `roundKey` null is the block-wide call. */
#[TypeScript]
final class BoardPlayCallData extends Data
{
    public function __construct(
        public readonly ?string $roundKey,
        public readonly string $issuedAt,
    ) {}

    public static function ofCall(PlayCall $call): self
    {
        return new self($call->roundKey(), $call->issued_at->toIso8601String());
    }
}
