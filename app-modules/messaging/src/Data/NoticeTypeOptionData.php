<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Konventix\Messaging\Notices\NoticeDelivery;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A notice type in the chains page's picker (D-NTF-02): its label, the
 * operator's delivery mode for it, and whether a chain is configured or
 * the default applies.
 */
#[TypeScript]
final class NoticeTypeOptionData extends Data
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly NoticeDelivery $delivery,
        public readonly bool $configured,
    ) {}
}
