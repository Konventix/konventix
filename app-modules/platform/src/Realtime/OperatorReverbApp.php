<?php

declare(strict_types=1);

namespace Konventix\Platform\Realtime;

use Illuminate\Contracts\Config\Repository;

/**
 * The operator console's own Reverb application (#374, D-RVB-01, ADR-0025
 * amendment). The admin host resolves no brand (ADR-0029), so it has no
 * brand application to talk to; this is the one application that is not a
 * brand row.
 *
 * Derived, not stored: HMAC-SHA256 of APP_KEY over fixed labels, so every
 * role of one deployment (web, queue, reverb) computes the same credentials
 * with nothing provisioned, and they rotate with APP_KEY. The three
 * REVERB_OPERATOR_* variables pin any part by hand. With no APP_KEY — the
 * boot `key:generate` runs in, CI and the Docker build stage — and no full
 * set of overrides there is no operator app at all, never an exception.
 *
 * Its broadcasts go through their own connection (`CONNECTION`), built once
 * per process from boot-time config and never mutated: the brand-swapped
 * `reverb` connection (`BrandBroadcasting`, #346) is not involved.
 */
final readonly class OperatorReverbApp
{
    public const string CONNECTION = 'reverb-operator';

    private const string LABEL = 'konventix.reverb.operator.';

    public function __construct(
        public string $id,
        public string $key,
        public string $secret,
    ) {}

    /**
     * The app for this deployment's configuration, or null when there is
     * nothing to derive it from.
     */
    public static function fromConfig(Repository $config): ?self
    {
        $appKey = $config->get('app.key');
        $overrides = (array) $config->get('reverb.operator', []);

        return self::derive(
            is_string($appKey) ? $appKey : '',
            self::stringOrNull($overrides['app_id'] ?? null),
            self::stringOrNull($overrides['key'] ?? null),
            self::stringOrNull($overrides['secret'] ?? null),
        );
    }

    /**
     * Overrides win part by part; an empty APP_KEY yields an app only when
     * all three parts are overridden.
     */
    public static function derive(string $appKey, ?string $id = null, ?string $key = null, ?string $secret = null): ?self
    {
        if ($appKey === '' && ($id === null || $key === null || $secret === null)) {
            return null;
        }

        return new self(
            id: $id ?? 'op'.substr(self::mac($appKey, 'id'), 0, 24),
            key: $key ?? substr(self::mac($appKey, 'key'), 0, 40),
            secret: $secret ?? substr(self::mac($appKey, 'secret'), 0, 40),
        );
    }

    /**
     * The broadcast connection a console broadcast goes out on: the operator
     * app while this deployment broadcasts through Reverb, otherwise the
     * default (`null`, `log`) — so a deployment or a test suite that is not
     * on Reverb never calls a Reverb host.
     */
    public static function broadcastConnection(Repository $config): ?string
    {
        if ($config->get('broadcasting.default') !== 'reverb') {
            return null;
        }

        return $config->has('broadcasting.connections.'.self::CONNECTION) ? self::CONNECTION : null;
    }

    private static function mac(string $appKey, string $part): string
    {
        return hash_hmac('sha256', self::LABEL.$part, $appKey);
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
