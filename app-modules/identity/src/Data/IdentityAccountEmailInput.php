<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Illuminate\Validation\Rule;
use Spatie\LaravelData\Data;

/**
 * Changing an account's sign-in address through the token API (#742), the
 * address half of the console's account form (`AdminUpdateUserData`).
 * `markVerified` skips the confirmation link; it matters only when the
 * address changes. The account is the `{user}` segment, a ULID here.
 */
final class IdentityAccountEmailInput extends Data
{
    public function __construct(
        public readonly string $email,
        public readonly bool $markVerified = false,
    ) {}

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore((string) request()->route('user'))],
            'markVerified' => ['sometimes', 'boolean'],
        ];
    }
}
