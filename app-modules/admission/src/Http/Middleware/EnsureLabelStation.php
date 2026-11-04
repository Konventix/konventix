<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Konventix\Admission\Labels\LabelStationActor;
use Konventix\Admission\Models\LabelStation;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates a label station against `/api/label-station/...` by its own
 * bearer token (#655), the way `EnsureEntranceDevice` does for scanners
 * (ADR-0033) but for a different device class: a station receives personal
 * data, an entrance device never does, so the two tokens open different doors.
 *
 * The station is resolved with `withoutBrandScope()`: the *token* determines
 * brand and event, never the request host. Unknown, revoked and expired
 * tokens all answer the same 401.
 */
final class EnsureLabelStation
{
    public const string ATTRIBUTE = 'label_station';

    public const string ACTOR = LabelStationActor::NAME;

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if ($token === null || $token === '') {
            return $this->unauthenticated();
        }

        $station = LabelStation::withoutBrandScope()
            ->where('token_hash', LabelStation::hashToken($token))
            ->first();

        if ($station === null || ! $station->isUsableAt(now())) {
            return $this->unauthenticated();
        }

        // Liveness for the console, written without touching updated_at.
        $station->forceFill(['last_seen_at' => now()])->saveQuietly();

        $request->attributes->set(self::ATTRIBUTE, $station);

        return $next($request);
    }

    private function unauthenticated(): Response
    {
        return response()->json(['message' => 'Unknown or revoked label station.'], 401);
    }
}
