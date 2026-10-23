<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the create and rename dialogs post (entrance PWA design §4.3): a name
 * of at most sixty characters, whether the door is a pickup point whose
 * devices hand over pre-ordered goods (ADR-0087 point 6), and the station of
 * the event's plan it stands at (D-ADM-09, #620). Uniqueness among the
 * event's doors and whether the station is the event's own and on its plan
 * are `Actions\SaveCheckpoint`'s to decide.
 */
#[TypeScript]
final class SaveCheckpointData extends Data
{
    public function __construct(
        public readonly string $name,
        /** Null (not sent) keeps what the door has; a new door is not a pickup point. */
        public readonly ?bool $handsOverPickups = null,
        /** The door's whole form: null (or not sent) clears the station. */
        public readonly ?string $stationId = null,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            'handsOverPickups' => ['nullable', 'boolean'],
            'stationId' => ['nullable', 'ulid'],
        ];
    }
}
