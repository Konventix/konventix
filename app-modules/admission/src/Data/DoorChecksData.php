<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Illuminate\Validation\Rule;
use Konventix\Admission\Models\EntranceEventProfile;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the console's Door checks tab saves (spec §4.4): the whole list, in
 * order. A row with a `key` is an existing check being kept (rename, reorder);
 * a row without one is new and gets its key from the server — the client never
 * invents a key. `SaveEventDoorChecks` refuses a key the stored list does not
 * hold.
 */
#[TypeScript]
final class DoorChecksData extends Data
{
    /**
     * @param  list<array{key: string|null, label: string, scope: string}>  $checks
     */
    public function __construct(
        #[LiteralTypeScriptType("Array<{ key: string | null; label: string; scope: 'first_entry' | 'every_entry' }>")]
        public readonly array $checks = [],
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'checks' => ['present', 'array', 'max:'.EntranceEventProfile::MAX_DOOR_CHECKS],
            'checks.*.key' => ['nullable', 'string', 'size:26'],
            'checks.*.label' => ['required', 'string', 'max:'.EventDoorCheckData::LABEL_MAX],
            'checks.*.scope' => ['required', Rule::in(EventDoorCheckData::SCOPES)],
        ];
    }
}
