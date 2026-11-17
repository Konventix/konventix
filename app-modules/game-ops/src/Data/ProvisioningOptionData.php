<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Enums\Provisioning;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A provisioning in the mode editor's picker: the stored value and the name
 * the console shows for it, from the server (A5, #783), like the engines.
 */
#[TypeScript]
final class ProvisioningOptionData extends Data
{
    public function __construct(
        public readonly Provisioning $value,
        public readonly string $label,
    ) {}

    /** @return list<self> every provisioning, in declaration order */
    public static function ofCases(): array
    {
        $options = [];

        foreach (Provisioning::cases() as $provisioning) {
            $options[] = new self($provisioning, $provisioning->label());
        }

        return $options;
    }
}
