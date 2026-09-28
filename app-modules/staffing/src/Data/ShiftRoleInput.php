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
        public readonly string $admissionRole,
        public readonly int $requiredHeadcount,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'id' => ['nullable', 'ulid'],
            'name' => ['required', 'string', 'max:80'],
            'admissionRole' => ['required', 'string', 'max:40'],
            'requiredHeadcount' => ['required', 'integer', 'min:0', 'max:500'],
        ];
    }
}
