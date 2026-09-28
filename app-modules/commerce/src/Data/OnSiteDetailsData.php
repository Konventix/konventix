<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The one thing a `on_site` row may say to the payer (ADR-0071, spec §2.2):
 * an optional sentence such as where the desk is. Stored as
 * `settlement_accounts.details`.
 */
#[TypeScript]
final class OnSiteDetailsData extends Data
{
    public const int MAX_INSTRUCTIONS = 500;

    public function __construct(
        public readonly ?string $instructions = null,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'instructions' => ['nullable', 'string', 'max:'.self::MAX_INSTRUCTIONS],
        ];
    }

    /**
     * @return array{instructions: string|null}
     */
    public function toDetails(): array
    {
        $instructions = $this->instructions === null ? '' : trim($this->instructions);

        return ['instructions' => $instructions === '' ? null : $instructions];
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function ofDetails(array $details): self
    {
        return new self(
            instructions: is_string($details['instructions'] ?? null) ? $details['instructions'] : null,
        );
    }
}
