<?php

declare(strict_types=1);

namespace Konventix\Support\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One person an escalation stage notified or skipped, as the request detail
 * names them. `name` is null for a deleted account.
 */
#[TypeScript]
final class SupportEscalationPersonData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $name,
    ) {}
}
