<?php

declare(strict_types=1);

namespace Konventix\GameOps\Enums;

/**
 * Why a session landed on the desk (spec §5.3, D-GOP-13). Carried as the
 * string value in `MatchSessionFailed::$reason`.
 */
enum FailureReason: string
{
    case ProvisioningFailed = 'provisioning_failed';
    case ConfigureFailed = 'configure_failed';
    case MissingGameAccounts = 'missing_game_accounts';
    case LeaseExpired = 'lease_expired';
    case HandlerLost = 'handler_lost';
    case ServerLost = 'server_lost';
}
