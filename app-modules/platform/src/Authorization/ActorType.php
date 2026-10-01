<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization;

/**
 * Who performed an operation (ADR-0015, ADR-0073). Stored in the audit trail
 * as `actor_type`, so the values are a contract: never rename one.
 */
enum ActorType: string
{
    case User = 'user';
    case ApiToken = 'api_token';
    case System = 'system';
}
