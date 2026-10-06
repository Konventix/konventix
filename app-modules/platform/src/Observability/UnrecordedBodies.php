<?php

declare(strict_types=1);

namespace Konventix\Platform\Observability;

/**
 * The marker for an outgoing HTTP call whose bodies must never be recorded
 * (#114, final review SEC-T). Telescope's `hideResponseParameters` hides a
 * key at a known path, but a list response hides nothing: TMT2's
 * `GET /api/matches` answers with every match's `gameServer.rconPassword`,
 * and a single match carries `logSecret` and `tmtSecret`. A module that
 * calls such a provider sends `headers()` with the request, and the host's
 * Telescope filter (`ObservabilityServiceProvider`) replaces the recorded
 * payload and response with `OMITTED` — method, URL, status and duration
 * stay, so the call is still visible.
 *
 * Lives in Platform so any module can mark its calls without the host
 * naming the module (ADR-0003).
 */
final class UnrecordedBodies
{
    public const string HEADER = 'X-Konventix-Unrecorded';

    public const string OMITTED = 'Omitted: this call carries credentials.';

    /**
     * @return array<string, string>
     */
    public static function headers(): array
    {
        return [self::HEADER => '1'];
    }
}
