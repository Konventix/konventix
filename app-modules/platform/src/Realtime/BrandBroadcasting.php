<?php

declare(strict_types=1);

namespace Konventix\Platform\Realtime;

use Closure;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Config\Repository;
use Konventix\Platform\Caching\RequestMemo;
use Konventix\Platform\Models\Brand;
use Pusher\Pusher;
use RuntimeException;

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
     *
     * Key and app id are applied eagerly; the secret is not read here. Under
     * Octane config is reset to the boot values for every request, so any
     * "already applied" shortcut never fires and an eager read would cost one
     * `brands` query per request. The driver instead gets a Pusher client that
     * fetches the secret on first use (`LazySecretPusher`): broadcasting auth,
     * an immediate broadcast or a queued one. Requests that sign nothing never
     * touch the column.
     */
    public function useBrand(Brand $brand): void
    {
        if ($brand->reverb_app_key === null) {
            return;
        }

        $connection = (array) $this->config->get('broadcasting.connections.reverb', []);
        $merged = [
            ...$connection,
            'key' => $brand->reverb_app_key,
            'app_id' => (string) $brand->getKey(),
        ];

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

        if (! $broadcaster instanceof PusherBroadcaster) {
            return;
        }

        $broadcaster->setPusher(new LazySecretPusher(
            (string) $brand->reverb_app_key,
            (string) $brand->getKey(),
            (array) ($merged['options'] ?? []),
            function () use ($brand, $merged): ?Pusher {
                $secret = $this->secretOf($brand);

                if ($secret === null) {
                    return null;
                }

                return $this->broadcastManager->pusher([...$merged, 'secret' => $secret]);
            },
        ));
    }

    /**
     * Run `$send` with broadcasts signed for `$brand`, whatever brand (or
     * none) is ambient, and put the previous signing client back afterwards.
     *
     * For sends whose brand comes from the data rather than the context
     * (#477): the bell push of a message dispatched from the console, the
     * CLI or the scheduler runs in a worker with no brand, where the `reverb`
     * driver still signs with the boot config — no app id at all, so Reverb
     * answers the publish with its router's "Not found." — or with whatever
     * brand an earlier job on the same worker left behind. Restoring keeps a
     * caller that has a brand of its own (a request, a job) signing with it
     * once this send is done.
     *
     * A brand without a Reverb app throws instead of falling through to the
     * ambient client: signing with another brand's credentials is the one
     * outcome ADR-0025 rules out.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $send
     * @return TResult
     */
    public function signedFor(Brand $brand, Closure $send): mixed
    {
        if ($brand->reverb_app_key === null) {
            throw new RuntimeException(sprintf('Brand [%s] has no Reverb application to sign with.', $brand->getKey()));
        }

        $previous = $this->signingState();

        try {
            $this->useBrand($brand);

            return $send();
        } finally {
            $this->restoreSigning($previous);
        }
    }

    /**
     * What signs broadcasts right now: the `reverb` connection config and the
     * Pusher client on its driver. Taken before `useBrand()` by anything that
     * must hand the previous signing back afterwards — `signedFor()`, and the
     * queue worker around every job that carries a brand (#477), so a later
     * brandless job on the same worker never signs with this one's brand.
     *
     * @return array{connection: mixed, pusher: Pusher|null}
     */
    public function signingState(): array
    {
        $broadcaster = $this->broadcastManager->driver('reverb');

        return [
            'connection' => $this->config->get('broadcasting.connections.reverb'),
            'pusher' => $broadcaster instanceof PusherBroadcaster ? $broadcaster->getPusher() : null,
        ];
    }

    /**
     * Put back what `signingState()` took. The driver is kept (#346: its
     * channel registrations must survive), only its client is swapped back.
     *
     * @param  array{connection: mixed, pusher: Pusher|null}  $state
     */
    public function restoreSigning(array $state): void
    {
        $this->config->set('broadcasting.connections.reverb', $state['connection']);

        $broadcaster = $this->broadcastManager->driver('reverb');

        if ($broadcaster instanceof PusherBroadcaster && $state['pusher'] instanceof Pusher) {
            $broadcaster->setPusher($state['pusher']);
        }
    }

    /**
     * The secret is never part of the cached brand row (`CachedRows`, spec
     * principle 6): a brand read from the database carries it, a brand
     * rehydrated from the cache does not, and then this one column is read
     * from the database on first use, memoised for the request only.
     */
    private function secretOf(Brand $brand): ?string
    {
        if (array_key_exists('reverb_app_secret', $brand->getAttributes())) {
            return $brand->reverb_app_secret;
        }

        $id = (string) $brand->getKey();

        /** @var string|null */
        return app(RequestMemo::class)->remember(
            "brand-secret:{$id}",
            static fn (): ?string => Brand::query()->whereKey($id)->value('reverb_app_secret'),
        );
    }
}
