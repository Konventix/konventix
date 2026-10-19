<?php

declare(strict_types=1);

namespace Konventix\Identity\Metrics;

use Konventix\Platform\Observability\MetricDefinition;
use Konventix\Platform\Observability\MetricKind;

/**
 * Identity's entries in the metric catalogue (ADR-0059). One counter: how
 * console sign-ins through the identity provider end (#534). Recorded by
 * `ConsoleOidcController`, not a listener — a refused sign-in is an HTTP
 * fact with no domain event, the `EventMetrics` precedent. No alert (R11).
 */
final class IdentityMetrics
{
    /** @return list<MetricDefinition> */
    public static function definitions(): array
    {
        return [
            new MetricDefinition(
                'identity_console_oidc_sign_ins_total',
                MetricKind::Counter,
                'Console sign-ins through OIDC by outcome: signed_in, no_role, no_console_access, account_locked, account_closed, address_conflict, invalid_response, unavailable.',
                ['outcome'],
            ),
        ];
    }
}
