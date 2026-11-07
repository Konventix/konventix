<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;

/**
 * The place an organiser moves one seat to (#279): looked up inside the
 * seat's brand, so a place of another brand's plan reads as a refusal.
 */
final class TransferSeatData extends Data
{
    public function __construct(
        public readonly string $placeId,
    ) {}

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return ['placeId' => ['required', 'ulid']];
    }
}
