<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Spatie\LaravelData\Data;

/**
 * The reason that goes with locking an account or marking its address
 * undeliverable (#742): required, like the console's form, and kept in the
 * audit entry.
 */
final class IdentityAccountReasonInput extends Data
{
    public function __construct(
        public readonly string $reason,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:255'],
        ];
    }
}
