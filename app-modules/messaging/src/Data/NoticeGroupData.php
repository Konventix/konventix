<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A notice group on the chains page (#649 AP3; Support's escalation groups,
 * #495): reusable across stages and notice types.
 */
#[TypeScript]
final class NoticeGroupData extends Data
{
    /**
     * @param  list<ChainMemberData>  $members
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly array $members,
    ) {}
}
