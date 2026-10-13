<?php

declare(strict_types=1);

namespace Konventix\Platform\Realtime;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use Pusher\Pusher;

/**
 * A Pusher client whose Reverb secret is only fetched when something signs.
 *
 * Under Octane every request starts from boot-time config, so `BrandBroadcasting`
 * has to point the shared `reverb` driver at the current brand on every request
 * (#346 forbids purging the driver). Reading `brands.reverb_app_secret` for that
 * would put one query on every brand-host request, including guest page-cache
 * hits that never broadcast or authorise anything. This client carries the
 * brand's key and app id eagerly, and builds the real, signing client from the
 * factory on first use only: broadcasting auth, an immediate broadcast or a
 * queued one. The secret is never stored beyond this object (spec principle 6).
 *
 * The parent is constructed with an empty secret and none of its signing paths
 * is reachable: every public method that signs or talks to the API delegates.
 */
final class LazySecretPusher extends Pusher
{
    private ?Pusher $real = null;

    /**
     * @param  array<string, mixed>  $options
     * @param  Closure(): ?Pusher  $factory  builds the signing client, or null when the brand has no secret
     */
    public function __construct(string $key, string $appId, array $options, private readonly Closure $factory)
    {
        parent::__construct($key, '', $appId, $options);
    }

    private function real(): Pusher
    {
        return $this->real ??= ($this->factory)() ?? throw new \RuntimeException('The brand has no Reverb secret to sign with.');
    }

    /**
     * @param  array<int, string>|string  $channels
     * @param  mixed  $data
     * @param  array<string, mixed>  $params
     */
    public function make_request($channels, string $event, $data, array $params = [], bool $already_encoded = false): Request
    {
        return $this->real()->make_request($channels, $event, $data, $params, $already_encoded);
    }

    /**
     * @param  array<int, string>|string  $channels
     * @param  array<string, mixed>  $params
     */
    public function trigger($channels, string $event, $data, array $params = [], bool $already_encoded = false): object
    {
        return $this->real()->trigger($channels, $event, $data, $params, $already_encoded);
    }

    /**
     * @param  array<int, string>|string  $channels
     * @param  array<string, mixed>  $params
     */
    public function triggerAsync($channels, string $event, $data, array $params = [], bool $already_encoded = false): PromiseInterface
    {
        return $this->real()->triggerAsync($channels, $event, $data, $params, $already_encoded);
    }

    public function sendToUser(string $user_id, string $event, $data, bool $already_encoded = false): object
    {
        return $this->real()->sendToUser($user_id, $event, $data, $already_encoded);
    }

    public function sendToUserAsync(string $user_id, string $event, $data, bool $already_encoded = false): PromiseInterface
    {
        return $this->real()->sendToUserAsync($user_id, $event, $data, $already_encoded);
    }

    /**
     * @param  array<int, array<string, mixed>>  $batch
     */
    public function make_batch_request(array $batch = [], bool $already_encoded = false): Request
    {
        return $this->real()->make_batch_request($batch, $already_encoded);
    }

    /**
     * @param  array<int, array<string, mixed>>  $batch
     */
    public function triggerBatch(array $batch = [], bool $already_encoded = false): object
    {
        return $this->real()->triggerBatch($batch, $already_encoded);
    }

    /**
     * @param  array<int, array<string, mixed>>  $batch
     */
    public function triggerBatchAsync(array $batch = [], bool $already_encoded = false): PromiseInterface
    {
        return $this->real()->triggerBatchAsync($batch, $already_encoded);
    }

    public function terminateUserConnections(string $user_id): object
    {
        return $this->real()->terminateUserConnections($user_id);
    }

    public function terminateUserConnectionsAsync(string $user_id): PromiseInterface
    {
        return $this->real()->terminateUserConnectionsAsync($user_id);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function getChannelInfo(string $channel, array $params = []): object
    {
        return $this->real()->getChannelInfo($channel, $params);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function getChannels(array $params = []): object
    {
        return $this->real()->getChannels($params);
    }

    public function getPresenceUsers(string $channel): object
    {
        return $this->real()->getPresenceUsers($channel);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function get(string $path, array $params = [], $associative = false)
    {
        return $this->real()->get($path, $params, $associative);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function post(string $path, $body, array $params = [])
    {
        return $this->real()->post($path, $body, $params);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function postAsync(string $path, $body, array $params = []): PromiseInterface
    {
        return $this->real()->postAsync($path, $body, $params);
    }

    /**
     * @param  array<string, mixed>  $user_data
     */
    public function authenticateUser(string $socket_id, array $user_data): string
    {
        return $this->real()->authenticateUser($socket_id, $user_data);
    }

    public function authorizeChannel(string $channel, string $socket_id, ?string $custom_data = null): string
    {
        return $this->real()->authorizeChannel($channel, $socket_id, $custom_data);
    }

    public function authorizePresenceChannel(string $channel, string $socket_id, string $user_id, $user_info = null): string
    {
        return $this->real()->authorizePresenceChannel($channel, $socket_id, $user_id, $user_info);
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function verifySignature(array $headers, string $body): void
    {
        $this->real()->verifySignature($headers, $body);
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function webhook(array $headers, string $body): object
    {
        return $this->real()->webhook($headers, $body);
    }
}
