<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the "Add station" dialog posts (#655). `checkpointId` null is an
 * event-wide station; whether it is a door of this event, and whether
 * `expiresAt` lies in the future, is `CreateLabelStation`'s to decide.
 */
#[TypeScript]
final class CreateLabelStationData extends Data
{
    public function __construct(
        public readonly string $label,
        public readonly ?string $checkpointId,
        public readonly int $rotate,
        public readonly string $expiresAt,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'label' => ['required', 'string', 'max:60'],
            'checkpointId' => ['nullable', 'string', 'max:26'],
            'rotate' => ['required', 'integer', 'in:0,90'],
            'expiresAt' => ['required', 'date'],
        ];
    }

    public function expiresAtInstant(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->expiresAt)->utc();
    }
}
