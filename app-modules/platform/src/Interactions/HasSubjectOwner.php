<?php

declare(strict_types=1);

namespace Konventix\Platform\Interactions;

/**
 * Optional: the person who owns the subject (a profile's wall owner) may delete comments on it, not only their authors — the profile wall's existing rule.
 */
interface HasSubjectOwner
{
    public function ownerId(string $id): ?string;
}
