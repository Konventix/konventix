<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Konventix\Platform\Observability\Metrics;
use Symfony\Component\HttpFoundation\Response;

/**
 * The PSP webhook throttle (#71, #178), registered as the named limiter
 * `commerce-webhooks` by `CommerceServiceProvider::configureRateLimiting()`.
 * `bootstrap/app.php` declares no `api` throttler, so without it the three
 * endpoints of `routes/api/commerce.php` are unlimited — and Mollie's and
 * Unzer's handlers answer *every* request with a call to the provider's own
 * API (ADR-0039's fetch-back model), so a flood spends the organizer's own
 * API quota, not just log lines.
 *
 * The limit (`commerce.webhooks.rate_limit`, 120 a minute) is generous on
 * purpose: it is a ceiling on abuse, never a shaper of real traffic. A
 * provider replaying a backlog after an outage, or a busy sale settling,
 * arrives in bursts from a small set of provider addresses, and a webhook
 * the PSP retries for days because we answered 429 is worse than the flood
 * this guards against. Zero or a non-numeric value falls back to 120.
 *
 * The key is provider plus source address, not the source alone. A flood at
 * one endpoint no longer spends another provider's budget, and one source
 * still cannot lock a provider out by flooding a different endpoint.
 *
 * The refusal is counted here, in the limiter's response callback, as
 * `payment_webhooks_total{outcome="throttled"}`: the throttle runs outside
 * `RecordWebhookMetrics`, so this is the only place a throttled call is
 * seen, and it is counted exactly once. Stripe, Mollie and Unzer all retry
 * a 429, and the `Retry-After` header the framework computes is what makes
 * the throttle harmless to them.
 */
final class WebhookThrottle
{
    public const string LIMITER = 'commerce-webhooks';

    private const int DEFAULT_PER_MINUTE = 120;

    /**
     * The provider is the last segment of the route name
     * (`api.commerce.webhooks.stripe`), so a new provider needs no change here.
     */
    public static function providerOf(Request $request): string
    {
        $name = (string) $request->route()?->getName();

        return substr($name, (int) strrpos($name, '.') + 1) ?: 'unknown';
    }

    public function limit(Request $request): Limit
    {
        return Limit::perMinute($this->perMinute())
            ->by(self::providerOf($request).'|'.($request->ip() ?? 'unknown'))
            ->response(fn (Request $request, array $headers): JsonResponse => $this->refuse($request, $headers));
    }

    /**
     * Logs and counts the refusal, then answers the framework's own 429 with
     * its `Retry-After` and `X-RateLimit-*` headers. The source address is
     * logged because a PSP's egress address is what tells a replayed backlog
     * from a flood; the body is never logged.
     *
     * @param  array<string, int|string>  $headers
     */
    private function refuse(Request $request, array $headers): JsonResponse
    {
        $provider = self::providerOf($request);

        app(Metrics::class)->increment('payment_webhooks_total', ['provider' => $provider, 'outcome' => 'throttled']);

        Log::warning('PSP webhook throttled.', [
            'provider' => $provider,
            'ip' => $request->ip(),
            'retry_after' => $headers['Retry-After'] ?? null,
        ]);

        return response()->json(['message' => 'Too Many Attempts.'], Response::HTTP_TOO_MANY_REQUESTS, $headers);
    }

    private function perMinute(): int
    {
        $value = config('commerce.webhooks.rate_limit');

        return is_int($value) && $value > 0 ? $value : self::DEFAULT_PER_MINUTE;
    }
}
