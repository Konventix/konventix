<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A team as the console submits it, for `CreateTeam` and `UpdateTeam`
 * (design §4.2). `requiresApproval` turns self-service claims into offers a
 * lead confirms (D-STF-01).
 */
#[TypeScript]
final class TeamInput extends Data
{
    public function __construct(
        public readonly string $name,
        public readonly ?string $area,
        public readonly bool $requiresApproval,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'area' => ['nullable', 'string', 'max:40'],
            'requiresApproval' => ['required', 'boolean'],
        ];
    }
}
