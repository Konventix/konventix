<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The block modal's Plan tab and the drag on the board (board design §4.1,
 * §7.3, §7.4). `roundOverrides` is keyed `"<bracket>|<round>"`
 * (`RoundShape::keyFor()`); a round whose two numbers are both empty has no
 * override and follows the block.
 */
#[TypeScript]
final class StagePlanData extends Data
{
    /**
     * The request's raw shape: `sometimes`/`*` validation rules do not force
     * every entry to itself be an array, so a round's value is read as
     * `mixed` here and `normalisedOverrides()` is what actually enforces
     * the `array{turnaround?: int, reserve?: int}` shape it is stored as.
     *
     * @param  array<string, mixed>  $roundOverrides
     */
    public function __construct(
        public readonly int $turnaroundMinutes,
        public readonly int $reserveMinutes,
        public readonly bool $calibrate,
        public readonly ?string $plannedStartsAt = null,
        public readonly ?int $entrantCountOverride = null,
        public readonly ?int $leaderboardMinutes = null,
        public readonly ?string $notes = null,
        public readonly array $roundOverrides = [],
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'turnaroundMinutes' => ['required', 'integer', 'min:5', 'max:1440'],
            'reserveMinutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'calibrate' => ['required', 'boolean'],
            'plannedStartsAt' => ['nullable', 'date'],
            'entrantCountOverride' => ['nullable', 'integer', 'min:2', 'max:4096'],
            'leaderboardMinutes' => ['nullable', 'integer', 'min:5', 'max:4320'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'roundOverrides' => ['sometimes', 'array'],
            'roundOverrides.*.turnaround' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'roundOverrides.*.reserve' => ['nullable', 'integer', 'min:0', 'max:1440'],
        ];
    }

    public function plannedStartsAtInstant(): ?CarbonImmutable
    {
        return $this->plannedStartsAt === null || $this->plannedStartsAt === ''
            ? null
            : CarbonImmutable::parse($this->plannedStartsAt)->utc();
    }

    /**
     * The overrides as stored: round keys only (`"<bracket>|<round>"`), empty
     * numbers dropped, rounds with nothing left dropped.
     *
     * @return array<string, array{turnaround?: int, reserve?: int}>
     */
    public function normalisedOverrides(): array
    {
        $overrides = [];

        foreach ($this->roundOverrides as $key => $values) {
            if (preg_match('/^[a-z_]*\|\d+$/', (string) $key) !== 1 || ! is_array($values)) {
                continue;
            }

            $kept = array_filter([
                'turnaround' => isset($values['turnaround']) ? (int) $values['turnaround'] : null,
                'reserve' => isset($values['reserve']) ? (int) $values['reserve'] : null,
            ], static fn (?int $value): bool => $value !== null);

            if ($kept !== []) {
                $overrides[(string) $key] = $kept;
            }
        }

        return $overrides;
    }
}
