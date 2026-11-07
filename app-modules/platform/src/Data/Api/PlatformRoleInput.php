<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Spatie\LaravelData\Data;

/**
 * The body that creates or replaces a role through the token API (#741).
 * `brand` (a slug) is read on create only: null makes an operator role. The
 * capabilities are the role's whole list, so an update that leaves one out
 * removes it; what the caller may grant is `GuardsRoleWrites`' decision, the
 * same as in the console. Unlike the console, a created role does not start
 * with console entry: the caller sends exactly the capabilities it means.
 */
final class PlatformRoleInput extends Data
{
    /** @param  list<string>  $permissions */
    public function __construct(
        public readonly string $name,
        public readonly array $permissions = [],
        public readonly ?string $brand = null,
    ) {}

    /** @return array<string, array<int, string>> */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'permissions' => ['array'],
            'permissions.*' => ['string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:64'],
        ];
    }
}
