<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\Models\ConsoleOidcSetting;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The console's own console-sign-in values (#534, spec §6.1) — the form and
 * what it starts from. Null everywhere means "the configuration decides";
 * the effective values and their sources are `ConsoleOidcStatusData`. The
 * secret is write-only: always null on the way out, a value replaces the
 * stored one, `removeClientSecret` drops it. The break-glass list is not
 * here on purpose (configuration only).
 */
#[TypeScript]
final class ConsoleOidcSettingsData extends Data
{
    public function __construct(
        public readonly ?bool $enabled,
        public readonly ?bool $enforce,
        public readonly ?string $issuer,
        public readonly ?string $clientId,
        public readonly ?string $clientSecret = null,
        public readonly bool $removeClientSecret = false,
        public readonly ?string $scopes = null,
        public readonly ?string $buttonLabel = null,
        public readonly ?string $groupsClaim = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'issuer' => ['nullable', 'string', 'max:255', 'url:https'],
            'clientId' => ['nullable', 'string', 'max:255'],
            'clientSecret' => ['nullable', 'string', 'max:2048'],
            'scopes' => ['nullable', 'string', 'max:255'],
            'buttonLabel' => ['nullable', 'string', 'max:64'],
            'groupsClaim' => ['nullable', 'string', 'max:64'],
        ];
    }

    public static function ofRow(?ConsoleOidcSetting $row): self
    {
        return new self(
            enabled: $row?->enabled,
            enforce: $row?->enforce,
            issuer: $row?->issuer,
            clientId: $row?->client_id,
            clientSecret: null,
            removeClientSecret: false,
            scopes: $row?->scopes,
            buttonLabel: $row?->button_label,
            groupsClaim: $row?->groups_claim,
        );
    }
}
