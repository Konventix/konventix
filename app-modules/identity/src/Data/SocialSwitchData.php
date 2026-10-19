<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\Enums\SocialAction;
use Konventix\Identity\Enums\SwitchSource;
use Konventix\Identity\Social\SocialProviderSettings;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One switch of one provider as a console card edits it (#533): what this
 * layer stores (null inherits), what it would inherit (the configuration for
 * the operator card, the operator's value for a brand card), what is in
 * effect (availability and rule 1 included), and which layer decided.
 */
#[TypeScript]
final class SocialSwitchData extends Data
{
    public function __construct(
        public readonly SocialAction $action,
        public readonly ?bool $stored,
        public readonly bool $inherited,
        public readonly bool $effective,
        public readonly SwitchSource $source,
    ) {}

    public static function forOperator(SocialProviderSettings $settings, string $provider, SocialAction $action): self
    {
        return new self(
            action: $action,
            stored: $settings->operatorValue($provider, $action),
            inherited: $settings->configDefault($provider, $action),
            effective: $settings->allows($provider, $action),
            source: $settings->switchSource($provider, $action),
        );
    }

    public static function forBrand(SocialProviderSettings $settings, string $provider, SocialAction $action, string $brandId): self
    {
        return new self(
            action: $action,
            stored: $settings->brandValue($brandId, $provider, $action),
            inherited: $settings->switchValue($provider, $action),
            effective: $settings->allows($provider, $action, $brandId),
            source: $settings->switchSource($provider, $action, $brandId),
        );
    }
}
