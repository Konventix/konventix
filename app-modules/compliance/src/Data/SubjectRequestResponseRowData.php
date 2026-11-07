<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Enums\ModuleResponseState;
use Konventix\Compliance\Models\DataSubjectRequestResponse;
use Konventix\Platform\Data\Concerns\OfModels;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One module's answer to a data-subject request on the detail page.
 */
#[TypeScript]
final class SubjectRequestResponseRowData extends Data
{
    use OfModels;

    public function __construct(
        public readonly string $module,
        public readonly ModuleResponseState $state,
        public readonly ?string $respondedAt,
    ) {}

    public static function ofModel(DataSubjectRequestResponse $response): self
    {
        return new self($response->module, $response->state, $response->responded_at?->toIso8601String());
    }
}
