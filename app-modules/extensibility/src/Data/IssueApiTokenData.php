<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Data;

use Carbon\CarbonImmutable;
use Spatie\LaravelData\Attributes\Validation\After;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
final class IssueApiTokenData extends Data
{
    /**
     * @param  list<string>  $roleIds
     */
    public function __construct(
        #[Max(120)]
        public readonly string $name,
        public readonly array $roleIds,
        #[After('now'), LiteralTypeScriptType('string | null')]
        public readonly ?CarbonImmutable $expiresAt,
        public readonly bool $neverExpires = false,
    ) {}

    /**
     * Nested or non-string entries are a 422, never a 500 further down.
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'roleIds' => ['present', 'array'],
            'roleIds.*' => ['string'],
        ];
    }
}
