<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The row a row ticket moves to (ADR-0090 point 6, design §7.3): the buyer's
 * "Change row" and the organiser's "Move row" post the same body. The row is
 * looked up inside the claim's brand and event; `MoveRowClaim` decides.
 */
#[TypeScript]
final class MoveRowData extends Data
{
    public function __construct(
        public readonly string $seatRowId,
    ) {}

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return ['seatRowId' => ['required', 'ulid']];
    }
}
