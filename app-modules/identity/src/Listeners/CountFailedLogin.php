<?php

declare(strict_types=1);

namespace Konventix\Identity\Listeners;

use Illuminate\Auth\Events\Failed;
use Konventix\Identity\BotGuard\LoginAccountLimit;
use Konventix\Identity\BotGuard\TorExitList;
use Konventix\Platform\Observability\Metrics;

/**
 * A failed password sign-in: one more against the address's hourly budget
 * (#769) and one on the counter the burst alert reads.
 *
 * Only the sign-in form counts. The framework's `Failed` event also fires from
 * other credential checks (a password confirmation, an API guard) that are not
 * what the budget is about. The counter's one label is the coarse network the
 * request came from, `tor` or `other`: bounded, and the only network fact the
 * application has without a geo database. No address, no IP, no name.
 */
final class CountFailedLogin
{
    public function __construct(
        private readonly LoginAccountLimit $limit,
        private readonly TorExitList $tor,
    ) {}

    public function handle(Failed $event): void
    {
        $request = request();

        if (! $request->routeIs('login.store')) {
            return;
        }

        if ($this->limit->enabled()) {
            $this->limit->hit($request);
        }

        app(Metrics::class)->increment('identity_login_failures_total', [
            'network' => $this->tor->contains($request->ip()) ? 'tor' : 'other',
        ]);
    }
}
