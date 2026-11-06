<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Enums\PolicyBindingKind;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A kind of thing a text can be bound to (ADR-0066), with its singular and
 * plural label for the "Where this applies" card.
 */
#[TypeScript]
final class PolicyBindingKindData extends Data
{
    public function __construct(
        public readonly string $value,
        public readonly string $label,
        public readonly string $plural,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public static function cases(): array
    {
        $rows = [];

        foreach (PolicyBindingKind::cases() as $kind) {
            $rows[] = (new self($kind->value, $kind->label(), $kind->pluralLabel()))->toArray();
        }

        return $rows;
    }
}
