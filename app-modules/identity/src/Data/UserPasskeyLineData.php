<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Laravel\Passkeys\Passkey;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One passkey of an account as the console shows it (#800): its id (to remove
 * it), the name the person gave it, the authenticator label and two instants.
 * Never the credential itself.
 */
#[TypeScript]
final class UserPasskeyLineData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $authenticator,
        public readonly ?string $lastUsedAt,
        public readonly string $createdAt,
    ) {}

    /**
     * @param  iterable<Passkey>  $passkeys
     * @return list<self>
     */
    public static function ofPasskeys(iterable $passkeys): array
    {
        $rows = [];

        foreach ($passkeys as $passkey) {
            $rows[] = new self(
                (string) $passkey->getKey(),
                $passkey->name,
                $passkey->authenticator,
                $passkey->last_used_at?->toIso8601String(),
                $passkey->created_at?->toIso8601String() ?? now()->toIso8601String(),
            );
        }

        return $rows;
    }
}
