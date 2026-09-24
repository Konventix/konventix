<?php

declare(strict_types=1);

namespace Konventix\Platform\Realtime;

use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Config\Repository;
use Konventix\Platform\Models\Brand;

/**
 * Points outbound broadcasting at the current brand's Reverb application
 * (ADR-0025): an event broadcast while brand A is resolved is signed with
 * brand A's credentials, and can therefore only reach brand A's channels.
 *
 * Called wherever brand context is established — the ResolveBrand middleware
 * on requests and the queue payload restore in workers. Under Octane the
 * config mutation would otherwise outlive the request, which is exactly why
 * every brand-context change must run through here rather than setting config
 * ad hoc.
 */
class BrandBroadcasting
{
    public function __construct(
        private readonly Repository $config,
        private readonly BroadcastManager $broadcastManager,
    ) {}

    /**
     * Sign broadcasts with the brand's Reverb app credentials.
     */
    public function useBrand(Brand $brand): void
    {
        if ($brand->reverb_app_key === null || $brand->reverb_app_secret === null) {
            return;
        }

        $this->apply([
            'key' => $brand->reverb_app_key,
            'secret' => $brand->reverb_app_secret,
            'app_id' => $brand->id,
        ]);
    }

    /**
     * @param  array<string, string>  $credentials
     */
    private function apply(array $credentials): void
    {
        $connection = (array) $this->config->get('broadcasting.connections.reverb', []);

        if (
            ($connection['key'] ?? null) === $credentials['key']
            && ($connection['app_id'] ?? null) === $credentials['app_id']
        ) {
            return;
        }

        $merged = [...$connection, ...$credentials];

        $this->config->set('broadcasting.connections.reverb', $merged);

        // The manager caches the constructed driver per connection, so the
        // first brand's credentials would otherwise sign every later
        // broadcast on this worker. purge('reverb') used to force a rebuild,
        // but that discards the PusherBroadcaster instance together with the
        // channel registrations routes/channels.php put on it, and every
        // later /broadcasting/auth on any channel then fails to match
        // (#346). Swap the Pusher client on the existing driver instead —
        // the registered channels are untouched.
        $broadcaster = $this->broadcastManager->driver('reverb');

        if ($broadcaster instanceof PusherBroadcaster) {
            $broadcaster->setPusher($this->broadcastManager->pusher($merged));
        }
    }
}
