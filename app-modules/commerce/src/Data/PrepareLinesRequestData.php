<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Attributes\Validation\ArrayType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Data;

/**
 * The pickup console's "prepared" form (F5d, D-COM-24): the lines the packer
 * ticked, or none to mean every line of the order that is not packed yet.
 * Inbound only, so no `#[TypeScript]`.
 */
final class PrepareLinesRequestData extends Data
{
    public function __construct(
        /** @var list<string>|null */
        #[Nullable, ArrayType, Max(200)]
        public readonly ?array $orderLineIds = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return ['orderLineIds.*' => ['string', 'ulid']];
    }
}
