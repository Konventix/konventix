<?php

declare(strict_types=1);

namespace Konventix\Identity\Metrics;

use Konventix\Platform\Observability\MetricDefinition;
use Konventix\Platform\Observability\MetricKind;

/**
 * Identity's entries in the metric catalogue (ADR-0059). How console sign-ins
 * through the identity provider end (#534), recorded by
 * `ConsoleOidcController`, not a listener — a refused sign-in is an HTTP
 * fact with no domain event, the `EventMetrics` precedent. No alert (R11).
 *
 * The bot guard's counters (#767-#769, D-BOT-01 to D-BOT-03) follow the same
 * rule. Every label is a closed set; none is an address, a name or an IP, and
 * the failed-sign-in counter's `network` is only `tor` or `other`.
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
            new MetricDefinition(
                'identity_signups_refused_total',
                MetricKind::Counter,
                'Sign-ups the bot guard refused, by reason: tor (exit node), honeypot (hidden field filled), too_fast (faster than the minimum fill time), stamp_invalid (time stamp missing, forged, replayed or expired). No account was created and nothing was sent.',
                ['reason'],
            ),
            new MetricDefinition(
                'identity_login_failures_total',
                MetricKind::Counter,
                'Failed password sign-ins on the sign-in form, by coarse network: tor (exit node of the Tor list) or other. No address, no IP.',
                ['network'],
            ),
            new MetricDefinition(
                'identity_login_account_limited_total',
                MetricKind::Counter,
                'Wrong passwords refused at once because the address had used up its failed attempts across all IPs (D-BOT-03). The right password is never refused.',
            ),
            new MetricDefinition(
                'identity_tor_exit_list_refreshes_total',
                MetricKind::Counter,
                'Hourly fetches of the Tor exit list: ok, or failed (the last list stays in use).',
                ['outcome'],
            ),
            new MetricDefinition(
                'identity_tor_exit_list_age_seconds',
                MetricKind::Gauge,
                'Seconds since the Tor exit list was last fetched successfully. Past the maximum age (24 hours by default) the list blocks nothing. No row until the first fetch.',
            ),
        ];
    }
}
