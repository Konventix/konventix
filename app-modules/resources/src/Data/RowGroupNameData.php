<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The group name a row ticket's buyer, or an organiser, submits (ADR-0090,
 * D-RES-14): plain text, `null` or empty to clear it. The limit (40 characters)
 * and the characters it refuses are `Actions\SetRowGroupName`'s — this only
 * bounds the request so a megabyte of text never reaches it. There is no word
 * filter: the length and the organisers' moderation are the control.
 */
#[TypeScript]
final class RowGroupNameData extends Data
{
    public function __construct(
        public readonly ?string $groupName,
    ) {}

    /**
     * Written in full — laravel-data replaces the inferred rules for the keys
     * returned here.
     *
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'groupName' => ['nullable', 'string', 'max:200'],
        ];
    }
}
