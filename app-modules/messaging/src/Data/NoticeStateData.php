<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Where a notice stands for the person reading about it (D-NTF-04): whether
 * somebody acknowledged it, who and when — what the other recipients see in
 * their inbox and on the timeline ("acknowledged by X at HH:MM") — and
 * whether this reader may still press the button.
 */
#[TypeScript]
final class NoticeStateData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $acknowledgedAt,
        public readonly ?string $acknowledgedBy,
        public readonly bool $canAcknowledge,
    ) {}
}
