<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\ConsoleSso\ConsoleOidcSettings;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What applies right now, and where each value comes from (#534, spec §6.3)
 * — read-only on the page. "Whether, never what" for the secret.
 */
#[TypeScript]
final class ConsoleOidcStatusData extends Data
{
    public function __construct(
        public readonly bool $enabled,
        public readonly bool $enforce,
        /** What "Default" means for the switch: the configuration alone. */
        public readonly bool $configEnabled,
        public readonly bool $configEnforce,
        public readonly ?string $issuer,
        public readonly ?string $clientId,
        public readonly string $scopes,
        public readonly string $buttonLabel,
        public readonly string $groupsClaim,
        public readonly bool $hasClientSecret,
        /** Issuer, client id and secret all resolve: sign-in can start. */
        public readonly bool $configured,
        /** @var array<string, string> column => database|environment|none */
        public readonly array $sources,
        public readonly string $callbackUrl,
        /** @var array<int, string> */
        public readonly array $breakGlassEmails,
    ) {}

    public static function ofSettings(ConsoleOidcSettings $settings, string $callbackUrl): self
    {
        $sources = [];

        foreach (ConsoleOidcSettings::FIELDS as $field) {
            $sources[$field] = $settings->source($field);
        }

        return new self(
            enabled: $settings->enabled(),
            enforce: $settings->enforce(),
            configEnabled: $settings->configurationFlag('enabled'),
            configEnforce: $settings->configurationFlag('enforce'),
            issuer: $settings->issuer(),
            clientId: $settings->clientId(),
            scopes: implode(' ', $settings->scopes()),
            buttonLabel: $settings->buttonLabel(),
            groupsClaim: $settings->groupsClaim(),
            hasClientSecret: $settings->hasClientSecret(),
            configured: $settings->configured(),
            sources: $sources,
            callbackUrl: $callbackUrl,
            breakGlassEmails: $settings->breakGlassEmails(),
        );
    }
}
