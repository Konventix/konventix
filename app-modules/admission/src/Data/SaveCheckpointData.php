<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the create and rename dialogs post (entrance PWA design §4.3): a name
 * of at most sixty characters. Uniqueness among the event's doors is
 * `Actions\SaveCheckpoint`'s to decide.
 */
#[TypeScript]
final class SaveCheckpointData extends Data
{
    public function __construct(
        public readonly string $name,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
        ];
    }
}
