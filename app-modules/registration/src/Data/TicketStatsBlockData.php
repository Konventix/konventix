<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Closure;
use Konventix\Registration\Blocks\TicketStatsBlock;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Stored payload of the `ticket-stats` static-page block (D-REG-25,
 * D-REG-26): which event, which of its registration types, and how much of
 * the figures a visitor is told. The figures themselves are looked up at
 * render time by {@see TicketStatsBlock::resolve()} into
 * {@see TicketStatsResolvedData} — a page never stores a count, and an
 * event ULID plus type ULIDs are the only foreign references a block may
 * keep (ADR-0004).
 *
 * `mode` `event` is one event-wide sum over the selected types (none
 * selected: every type of the event); `types` lists the selected types one
 * row each and needs at least one. `display` `status` reduces the block to
 * "available / only a few left / sold out" and keeps every number out of the
 * rendered props; `fewLeftThreshold` is the remaining places at or below
 * which a block says "only a few left" (0 never does).
 */
#[TypeScript]
final class TicketStatsBlockData extends Data
{
    public const string MODE_EVENT = 'event';

    public const string MODE_TYPES = 'types';

    public const string DISPLAY_NUMBERS = 'numbers';

    public const string DISPLAY_STATUS = 'status';

    public const int DEFAULT_FEW_LEFT_THRESHOLD = 10;

    /**
     * @param  'event'|'types'  $mode
     * @param  list<string>  $registrationTypeIds
     * @param  'numbers'|'status'  $display
     */
    public function __construct(
        public readonly string $eventId,
        #[LiteralTypeScriptType("'event' | 'types'")]
        public readonly string $mode = self::MODE_EVENT,
        #[LiteralTypeScriptType('string[]')]
        public readonly array $registrationTypeIds = [],
        #[LiteralTypeScriptType("'numbers' | 'status'")]
        public readonly string $display = self::DISPLAY_NUMBERS,
        public readonly int $fewLeftThreshold = self::DEFAULT_FEW_LEFT_THRESHOLD,
        public readonly ?string $label = null,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'eventId' => ['required', 'string', 'ulid'],
            'mode' => ['required', 'string', 'in:'.self::MODE_EVENT.','.self::MODE_TYPES],
            'registrationTypeIds' => ['present', 'array', 'max:50', 'required_if:mode,'.self::MODE_TYPES, static fn (string $attribute, mixed $value, Closure $fail) => is_array($value) && ! array_is_list($value)
                ? $fail(__('The registration types must be a list.'))
                : null],
            'registrationTypeIds.*' => ['required', 'string', 'ulid', 'distinct'],
            'display' => ['required', 'string', 'in:'.self::DISPLAY_NUMBERS.','.self::DISPLAY_STATUS],
            'fewLeftThreshold' => ['required', 'integer', 'min:0', 'max:100000'],
            'label' => ['nullable', 'string', 'max:255'],
        ];
    }
}
