<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Route;
use Konventix\GameOps\Models\MatchSession;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the desk's session list (spec §11). Reads the extra columns
 * `SessionsQuery` selects (`game_name`, `mode_name`, `deployment_*`).
 * Never a password: the endpoint is host and port, nothing else.
 */
#[TypeScript]
final class SessionRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $gameLabel,
        public readonly string $brandName,
        public readonly ?string $eventName,
        public readonly ?string $scheduledAt,
        public readonly string $state,
        public readonly bool $unhealthy,
        public readonly ?string $failureReason,
        public readonly ?string $provider,
        public readonly ?string $endpoint,
        public readonly ?string $expiresAt,
        /** #818: the tournament desk at this session's match; null where Competition's console has no desk. */
        public readonly ?string $deskUrl = null,
    ) {}

    public static function ofRow(MatchSession $session, string $brandName, ?string $eventName): self
    {
        $host = $session->getAttribute('deployment_host');
        $port = $session->getAttribute('deployment_port');
        $expires = $session->getAttribute('deployment_expires_at');

        return new self(
            id: (string) $session->getKey(),
            label: self::labelOf($session),
            gameLabel: self::gameLabelOf($session),
            brandName: $brandName,
            eventName: $eventName,
            scheduledAt: $session->scheduled_at->toIso8601String(),
            state: $session->state->value,
            unhealthy: $session->unhealthy_since !== null,
            failureReason: $session->failure_reason?->value,
            provider: $session->getAttribute('deployment_provider'),
            endpoint: ($host !== null && $port !== null) ? $host.':'.$port : null,
            expiresAt: $expires === null ? null : CarbonImmutable::parse((string) $expires)->toIso8601String(),
            deskUrl: self::deskUrlOf($session),
        );
    }

    /**
     * #818: the tournament desk with this session's match in view. By route
     * name behind `Route::has()`, the way Competition's desk links back to
     * GameOps (RUN-17), so this module imports nothing of Competition.
     */
    public static function deskUrlOf(MatchSession $session): ?string
    {
        return Route::has('admin.competitions.desk')
            ? route('admin.competitions.desk', ['competition' => $session->competition_id, 'match' => $session->competition_match_id], absolute: false)
            : null;
    }

    /** "Team Rocket vs Team Aqua", in slot order. */
    public static function labelOf(MatchSession $session): string
    {
        return implode(' vs ', array_map(
            static fn (array $side): string => (string) $side['name'],
            $session->sides,
        ));
    }

    /** "Counter-Strike 2 · 5v5", from the query's join. */
    public static function gameLabelOf(MatchSession $session): string
    {
        return implode(' · ', array_filter([
            $session->getAttribute('game_name'),
            $session->getAttribute('mode_name'),
        ]));
    }
}
