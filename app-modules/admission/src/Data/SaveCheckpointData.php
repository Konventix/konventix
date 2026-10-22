<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the create and rename dialogs post (entrance PWA design §4.3): a name
 * of at most sixty characters, and whether the door is a pickup point whose
 * devices hand over pre-ordered goods (ADR-0087 point 6). Uniqueness among
 * the event's doors is `Actions\SaveCheckpoint`'s to decide.
 */
#[TypeScript]
final class SaveCheckpointData extends Data
{
    public function __construct(
        public readonly string $name,
        /** Null (not sent) keeps what the door has; a new door is not a pickup point. */
        public readonly ?bool $handsOverPickups = null,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            'handsOverPickups' => ['nullable', 'boolean'],
        ];
    }
}
