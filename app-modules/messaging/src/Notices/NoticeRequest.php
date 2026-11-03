<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;

/**
 * What a module hands `RaiseNotice` (D-NTF-02): the type, where it happened,
 * what it is about, the key that makes it one notice however often the
 * module reports it, and the module's own typed payload (ADR-0009).
 *
 * - `brandId`: the brand the subject belongs to; null for a subject without
 *   one (a console filing), which then needs `operatorId`, or the operator
 *   the request resolved, or the instance's single operator (ADR-0001).
 * - `subjectType`/`subjectId`: the module's row, as the type's
 *   `NoticeSubject` understands it; Messaging never reads it (ADR-0004).
 * - `dedupeKey`: unique within the type and never reused — scope it in the
 *   key (`payment-failed:{orderId}`, `stock-exhausted:{variantId}:{date}`).
 *   A second raise with the same key is a no-op (D-ESC-10).
 * - `payload`: what the type's template renders; a string `url` becomes the
 *   in-app row's link. Messaging stores it as an array and adds
 *   `acknowledgeUrl` per recipient when it sends (unless the type is not
 *   `acknowledgeable`).
 * - `occurredAt`: when the subject happened, if not now — the notice's
 *   raise time, which a delayed stage 1 counts from (D-ESC-03, "ab
 *   Eingang"). Support passes the request's creation, so a listener that
 *   runs late does not push stage 1 back. Null, or a time in the future,
 *   means now.
 */
final readonly class NoticeRequest
{
    public function __construct(
        public string $typeKey,
        public ?string $brandId,
        public string $subjectType,
        public string $subjectId,
        public string $dedupeKey,
        public Data $payload,
        public ?string $operatorId = null,
        public ?CarbonImmutable $occurredAt = null,
    ) {}
}
