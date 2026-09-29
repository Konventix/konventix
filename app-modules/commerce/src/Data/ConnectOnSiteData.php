<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Platform\Rules\VisibleBrand;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Connecting pay at the entrance for a brand (ADR-0071 point 1): which
 * brand, the button's own words, and the optional sentence for the payer
 * (`OnSiteDetailsData`'s rules, merged).
 */
#[TypeScript]
final class ConnectOnSiteData extends Data
{
    public function __construct(
        public readonly string $brandId,
        public readonly ?string $checkoutLabel = null,
        public readonly ?string $instructions = null,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'brandId' => ['required', 'ulid', new VisibleBrand],
            'checkoutLabel' => ['nullable', 'string', 'max:80'],
            ...OnSiteDetailsData::rules(),
        ];
    }

    public function details(): OnSiteDetailsData
    {
        return new OnSiteDetailsData(instructions: $this->instructions);
    }
}
