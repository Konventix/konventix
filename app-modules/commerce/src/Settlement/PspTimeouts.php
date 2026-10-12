<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

/**
 * How long one call to Stripe, Mollie or Unzer may take, and how often a
 * failed network attempt is tried again (0.24.0, spec §7).
 *
 * Without it every SDK brought its own idea: Stripe waits 30 s to connect
 * and 80 s in total, Unzer 60 s for both, Mollie 2 s and 10 s but then tries
 * five more times with a growing pause — a payer at checkout, or a web worker
 * under a rush, could hang on one provider call for well over a minute. Each
 * `Sdk*Api` hands these three numbers to its SDK through that SDK's own
 * configuration surface.
 *
 * A zero or non-numeric timeout falls back to the default rather than meaning
 * "off": cURL reads a zero connect timeout as its own 300 s and a zero total
 * as "wait for ever", which is the opposite of what anyone setting it meant.
 * A retry count of zero is honoured — no second attempt.
 */
final readonly class PspTimeouts
{
    public const int DEFAULT_CONNECT_SECONDS = 5;

    public const int DEFAULT_TOTAL_SECONDS = 15;

    public const int DEFAULT_RETRIES = 1;

    public function __construct(
        public int $connectSeconds,
        public int $totalSeconds,
        public int $retries,
    ) {}

    public static function fromConfig(): self
    {
        $connect = (int) config('commerce.psp_timeouts.connect', self::DEFAULT_CONNECT_SECONDS);
        $total = (int) config('commerce.psp_timeouts.total', self::DEFAULT_TOTAL_SECONDS);
        $retries = (int) config('commerce.psp_timeouts.retries', self::DEFAULT_RETRIES);

        return new self(
            connectSeconds: $connect > 0 ? $connect : self::DEFAULT_CONNECT_SECONDS,
            totalSeconds: $total > 0 ? $total : self::DEFAULT_TOTAL_SECONDS,
            retries: max(0, $retries),
        );
    }
}
