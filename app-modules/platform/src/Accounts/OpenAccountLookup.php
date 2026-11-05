<?php

declare(strict_types=1);

namespace Konventix\Platform\Accounts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Finds the person behind an account id, only while the account is open.
 * Identity implements it (ADR-0004: other modules do not import its User
 * model); the MCP server asks it on every call, so a locked, erased or merged
 * account stops working at once even with a token that has not yet expired.
 */
interface OpenAccountLookup
{
    /** The account, or null when it does not exist or is locked, anonymized or merged. */
    public function find(string $userId): ?Authenticatable;
}
