<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One role row of a shift as the console submits it. `id` is present for a
 * role that already exists and absent for a new one; a stored role missing
 * from the submission is a removal (`UpdateShift::syncRoles()`).
 */
#[TypeScript]
final class ShiftRoleInput extends Data
{
    public function __construct(
        public readonly ?string $id,
        public readonly string $name,
        public readonly int $requiredHeadcount,
        public readonly string $admissionRole = 'crew',
    ) {}

    /**
     * The badge role is no longer an input (#661, D-CRW-01): a crew member has
     * one ticket with the role `crew`. The field is still accepted so a client
     * that sends it, or a stored role that has one, is never refused; a value
     * that is too long is cut rather than rejected, an empty one reads `crew`.
     *
     * @param  array<array-key, mixed>  $properties
     * @return array<array-key, mixed>
     */
    public static function prepareForPipeline(array $properties): array
    {
        $given = $properties['admissionRole'] ?? null;
        $role = is_string($given) ? trim($given) : '';
        $properties['admissionRole'] = $role === '' ? 'crew' : mb_substr($role, 0, 40);

        return $properties;
    }

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'id' => ['nullable', 'ulid'],
            'name' => ['required', 'string', 'max:80'],
            'admissionRole' => ['nullable', 'string'],
            'requiredHeadcount' => ['required', 'integer', 'min:0', 'max:500'],
        ];
    }
}
