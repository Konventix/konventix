<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Models\DataSubjectRequestResponse;
use Spatie\LaravelData\Data;

/** One module's answer to a data subject request, as the token API lists it in a single request's answer (#740). */
final class ComplianceSubjectRequestResponseData extends Data
{
    public function __construct(
        public readonly string $module,
        public readonly string $state,
        public readonly ?string $respondedAt,
    ) {}

    public static function ofModel(DataSubjectRequestResponse $response): self
    {
        return new self(
            module: $response->module,
            state: $response->state->value,
            respondedAt: $response->responded_at?->toIso8601String(),
        );
    }
}
