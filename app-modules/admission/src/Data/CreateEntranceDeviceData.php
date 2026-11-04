<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the "Add device" dialog posts (entrance PWA design §4.2). `expiresAt`
 * is the instant the browser resolved from the wall clock the operator typed
 * (`toInstant()`); `expiresAtInstant()` normalises whatever offset arrives to
 * UTC (`.ai/rules/js.md`). Whether it lies in the future and whether the
 * checkpoint is a door of this event are `CreateEntranceDevice`'s to decide.
 */
#[TypeScript]
final class CreateEntranceDeviceData extends Data
{
    public function __construct(
        public readonly string $label,
        public readonly ?string $checkpointId,
        public readonly string $expiresAt,
        public readonly ?string $laneId = null,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'label' => ['required', 'string', 'max:60'],
            'checkpointId' => ['nullable', 'string', 'max:26'],
            'expiresAt' => ['required', 'date'],
            'laneId' => ['nullable', 'string', 'max:26'],
        ];
    }

    public function expiresAtInstant(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->expiresAt)->utc();
    }
}
