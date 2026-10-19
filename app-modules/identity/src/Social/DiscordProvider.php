<?php

declare(strict_types=1);

namespace Konventix\Identity\Social;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use SocialiteProviders\Discord\Provider as DiscordDriver;
use SocialiteProviders\Manager\Config;
use Throwable;

/**
 * Discord, the second social driver (decision log D-IDN-01, amended twice;
 * #533, ADR-0082).
 *
 * OAuth 2.0, so unlike Steam it needs an application: one per operator, its
 * client id and secret resolved per request by `SocialProviderSettings`
 * (console row before `services.discord.*`). Without both the provider is
 * unavailable and every switch reads off.
 *
 * - **CSRF:** Socialite's stateful flow — a `state` stored in the brand's
 *   session at redirect and compared at the callback — is the defence our
 *   Steam nonce supplies for OpenID.
 * - **Scopes:** `identify email`. The address Discord returns only pre-fills
 *   the sign-up form; it is never trusted as verified (the ordinary
 *   verification mail follows) and never links to an existing account.
 * - **Octane** (.ai/rules/social.md): the factory and the driver are resolved
 *   at call time, the request is re-set, and the redirect URL and the client
 *   pair are set on the driver on every use — the registry holding this
 *   class is a singleton, the factory caches drivers, and the callback must
 *   land on the host the person came from.
 */
final class DiscordProvider implements SocialProvider
{
    public const KEY = 'discord';

    /** Discord's developer portal accepts at most ten redirect URLs. */
    public const CALLBACK_URL_LIMIT = 10;

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Discord';
    }

    public function redirect(): RedirectResponse
    {
        return $this->driver()->redirect();
    }

    public function identityFromCallback(Request $request): SocialIdentityData
    {
        try {
            $user = $this->driver()->user();
        } catch (Throwable $exception) {
            // A declined consent, a stale or forged `state`, a code Discord
            // will not exchange, Discord being down: one refusal for all.
            throw new SocialAuthenticationFailed('The Discord callback could not be verified.', previous: $exception);
        }

        $id = (string) $user->getId();

        // A Discord user id is a snowflake: digits, at most 20 of them.
        if (preg_match('/^\d{1,20}$/', $id) !== 1) {
            throw new SocialAuthenticationFailed('The Discord callback carried no usable identifier.');
        }

        /** @var array<string, mixed> $raw */
        $raw = $user->getRaw();

        return new SocialIdentityData(
            provider: self::KEY,
            providerUserId: $id,
            nickname: self::text($raw['global_name'] ?? null) ?? self::text($raw['username'] ?? null) ?? self::text($user->getNickname()),
            avatarUrl: self::text($user->getAvatar()),
            email: self::text($user->getEmail()),
        );
    }

    public function credentialConfigKeys(): array
    {
        return [
            'client_id' => 'services.discord.client_id',
            'client_secret' => 'services.discord.client_secret',
        ];
    }

    public function requiredCredentials(): array
    {
        return ['client_id', 'client_secret'];
    }

    public function profileUrl(string $providerUserId): string
    {
        return 'https://discord.com/users/'.rawurlencode($providerUserId);
    }

    public function callbackUrlLimit(): int
    {
        return self::CALLBACK_URL_LIMIT;
    }

    /**
     * The driver for *this* request: its request, the callback on its host,
     * this request's client pair, exactly the two scopes (`setScopes`, not
     * `scopes`, which would merge into a cached driver's list).
     *
     * Typed `object` because under `Socialite::fake()` the factory hands back
     * a `FakeProvider` that forwards these calls to the real driver.
     *
     * @return DiscordDriver
     */
    private function driver(): object
    {
        $credentials = app(SocialProviderSettings::class)->credentials(self::KEY);
        $callback = route('social.callback', ['provider' => self::KEY]);

        /** @var DiscordDriver $driver */
        $driver = app(SocialiteFactory::class)->driver(self::KEY);

        $driver->setRequest(request());
        $driver->setConfig(new Config((string) $credentials->clientId, (string) $credentials->clientSecret, $callback));
        $driver->setScopes(['identify', 'email']);

        return $driver;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
