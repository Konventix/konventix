<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A holder of a role on the role screen: the name and email Identity answers
 * through the `UserDirectory`. An account that no longer exists arrives
 * without them and the page shows its ULID.
 */
#[TypeScript]
final class RoleMemberData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $name,
        public readonly ?string $email,
        public readonly ?string $username = null,
    ) {}

    /**
     * @param  array{name?: string, email?: string, username?: string}|null  $entry  the directory's answer for the account
     */
    public static function ofDirectoryEntry(string $id, ?array $entry): self
    {
        return new self(
            $id,
            ($entry['name'] ?? '') !== '' ? $entry['name'] : null,
            $entry['email'] ?? null,
            ($entry['username'] ?? '') !== '' ? $entry['username'] : null,
        );
    }
}
