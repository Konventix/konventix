<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The organiser's swap of two holders of one row ticket (ADR-0090, design
 * §7.4): the two tickets by id; `SwapRowSeats` swaps their seats crosswise.
 */
#[TypeScript]
final class SwapRowSeatsData extends Data
{
    public function __construct(
        public readonly string $firstAdmissionId,
        public readonly string $secondAdmissionId,
    ) {}

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'firstAdmissionId' => ['required', 'ulid'],
            'secondAdmissionId' => ['required', 'ulid', 'different:firstAdmissionId'],
        ];
    }
}
