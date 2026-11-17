<?php

declare(strict_types=1);

namespace Konventix\Support\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One account the console can name as a report's assignee, in the picker or
 * the inbox filter. A null `name` (and `email`) is a deleted account: the id
 * is all that is left of it.
 */
#[TypeScript]
final class SupportAssigneeOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $name,
        public readonly ?string $email,
        public readonly ?string $username = null,
    ) {}
}
