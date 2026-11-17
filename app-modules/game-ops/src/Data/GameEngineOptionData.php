<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Enums\GameEngine;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * An engine in the game editor's picker: the stored value and the name the
 * console shows for it, from the server (D-GOP-36), so no page spells out
 * what `manual` means.
 */
#[TypeScript]
final class GameEngineOptionData extends Data
{
    public function __construct(
        public readonly GameEngine $value,
        public readonly string $label,
    ) {}

    /** @return list<self> every engine, in declaration order */
    public static function ofCases(): array
    {
        $options = [];

        foreach (GameEngine::cases() as $engine) {
            $options[] = new self($engine, $engine->label());
        }

        return $options;
    }
}
