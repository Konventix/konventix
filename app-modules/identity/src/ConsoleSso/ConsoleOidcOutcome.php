<?php

declare(strict_types=1);

namespace Konventix\Identity\ConsoleSso;

/**
 * How a console OIDC sign-in ended (#534) — the `outcome` label of
 * `identity_console_oidc_sign_ins_total` (a bounded set, observability.md)
 * and the sentence the login page shows. Deliberately few sentences: which
 * check a refused answer failed is in the log line, not on the page.
 */
enum ConsoleOidcOutcome: string
{
    case SignedIn = 'signed_in';
    case NoRole = 'no_role';
    case NoConsoleAccess = 'no_console_access';
    case AccountLocked = 'account_locked';
    case AccountClosed = 'account_closed';
    case AddressConflict = 'address_conflict';
    case InvalidResponse = 'invalid_response';
    case Unavailable = 'unavailable';

    public function message(): string
    {
        return match ($this) {
            self::SignedIn => '',
            self::NoRole, self::NoConsoleAccess => __('No console access is set up for your account.'),
            self::AccountLocked => __('This account has been locked. Contact support to regain access.'),
            self::AccountClosed, self::InvalidResponse => __('That sign-in could not be completed. Please try again.'),
            self::AddressConflict => __('Your account cannot be set up automatically. Ask an operator administrator to link it.'),
            self::Unavailable => __('The sign-in service cannot be reached right now. Try again later.'),
        };
    }
}
