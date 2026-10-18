<?php

declare(strict_types=1);

namespace Konventix\Staffing\Exceptions;

use RuntimeException;

/**
 * A lead tried to place somebody who is not a member of the role's brand.
 * Only the brand's members are assignable — the picker offers no one else,
 * and a hand-crafted id must not put a stranger on the crew (or on the public
 * crew section). The console answers it as a field error under `userId`.
 */
final class NotABrandMember extends RuntimeException
{
    public static function for(string $userId, string $brandId): self
    {
        return new self(sprintf('User [%s] is not a member of brand [%s].', $userId, $brandId));
    }
}
