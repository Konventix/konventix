<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Carbon\CarbonImmutable;
use Konventix\Competition\Enums\PauseKind;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The board's pause editor (board design §4.2, §7.3). A slow pause needs its
 * factor, 0.05 to 0.95 — the night at 0.30.
 */
#[TypeScript]
final class PauseData extends Data
{
    public function __construct(
        public readonly string $label,
        public readonly string $startsAt,
        public readonly string $endsAt,
        public readonly PauseKind $kind,
        public readonly ?float $slowFactor = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'label' => ['required', 'string', 'max:120'],
            'startsAt' => ['required', 'date'],
            'endsAt' => ['required', 'date', 'after:startsAt'],
            'kind' => ['required', 'string', 'in:stop,slow'],
            'slowFactor' => ['nullable', 'numeric', 'between:0.05,0.95', 'required_if:kind,slow'],
        ];
    }

    public function startsAtInstant(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->startsAt)->utc();
    }

    public function endsAtInstant(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->endsAt)->utc();
    }

    public function factor(): ?float
    {
        return $this->kind === PauseKind::Slow ? round((float) $this->slowFactor, 2) : null;
    }
}
