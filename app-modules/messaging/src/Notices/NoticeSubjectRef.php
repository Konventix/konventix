<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

/**
 * The subject of one raised notice as a `NoticeSubject` is asked about it:
 * the module's row, where it lives, and the payload it was raised with.
 * Plain values — the implementation reads its own tables, never Messaging's.
 */
final readonly class NoticeSubjectRef
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $typeKey,
        public string $operatorId,
        public ?string $brandId,
        public string $subjectType,
        public string $subjectId,
        public array $payload = [],
    ) {}
}
