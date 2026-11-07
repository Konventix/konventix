<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Data;

use Carbon\CarbonImmutable;
use Konventix\Platform\Money\Cents;
use Spatie\LaravelData\Attributes\Validation\After;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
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
        #[Regex(Cents::AMOUNT_PATTERN)]
        public readonly string $moneyLimit = '0',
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

    /** What the token may move per 24 hours, in cents (#743). */
    public function moneyLimitCents(): int
    {
        return Cents::parse($this->moneyLimit);
    }
}
