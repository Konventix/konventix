<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the enrolment dialog shows once after a station is created (#655): the
 * token as text and the API base the Pi is configured with. Built from the
 * session's one-time entry; nothing here is stored.
 */
#[TypeScript]
final class IssuedLabelStationData extends Data
{
    public function __construct(
        public readonly string $stationId,
        public readonly string $label,
        public readonly string $token,
        public readonly ?string $apiBase,
    ) {}
}
