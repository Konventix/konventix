<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A shift as the console submits it, for `CreateShift` and `UpdateShift`.
 *
 * `startsAt`/`endsAt` are wall-clock `Y-m-d\TH:i:s` in the **event's**
 * timezone, not instants: a lead types "18:00 on Friday" and means the
 * venue's Friday. `ResolvesShiftWindow` turns them into UTC instants.
 *
 * `roles` is a typed array rather than a `DataCollection`, the way every
 * other `#[TypeScript]` Data class types its rows (`TicketManagerData`): the
 * transformer cannot read a `DataCollection<int, X>` annotation.
 */
#[TypeScript]
final class ShiftInput extends Data
{
    /**
     * @param  array<int, ShiftRoleInput>  $roles
     */
    public function __construct(
        public readonly string $teamId,
        public readonly string $title,
        public readonly string $startsAt,
        public readonly string $endsAt,
        /** @var array<int, ShiftRoleInput> */
        #[DataCollectionOf(ShiftRoleInput::class)]
        public readonly array $roles,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'teamId' => ['required', 'ulid'],
            'title' => ['required', 'string', 'max:120'],
            'startsAt' => ['required', 'date_format:Y-m-d\TH:i:s'],
            'endsAt' => ['required', 'date_format:Y-m-d\TH:i:s', 'after:startsAt'],
            'roles' => ['present', 'array'],
        ];
    }

    /**
     * The rules a request is validated by, console and token API alike:
     * `rules()` with `ShiftRoleInput`'s lifted onto `roles.*.` (ADR-0009,
     * Agenda's pattern), so an error keys to the row it belongs to. A key
     * both define keeps both lists.
     *
     * @return array<string, list<string>>
     */
    public static function requestRules(): array
    {
        $rules = self::rules();
        // Role names are unique per shift (`shift_roles_shift_id_name_unique`).
        // It lives here, not in `rules()`: `distinct` on a wildcard key only
        // means something in the lifted form rules, and would be a trap for
        // anything validating the Data class on its own.
        $rules['roles.*.name'] = ['distinct'];

        foreach (ShiftRoleInput::rules() as $field => $rule) {
            $key = "roles.*.{$field}";
            $rules[$key] = [...$rule, ...($rules[$key] ?? [])];
        }

        return $rules;
    }
}
