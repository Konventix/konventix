<?php

declare(strict_types=1);

namespace Konventix\Identity\Social;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * One way into an account that is not an email and a password.
 *
 * SPEC.md: "Social login behind a `SocialProvider` driver contract. Steam is a
 * driver, so are Discord, Google, and whatever comes next." Steam and Discord
 * are the drivers (decision log D-IDN-01, amended twice; ADR-0082), and this
 * contract is what stops either from being hardcoded — the shape below is
 * deliberately the *hardest* case rather than the average one, so an OAuth2
 * provider slots in without widening it:
 *
 * - `identityFromCallback()` returns an identity, not a user. Deciding whether
 *   that identity logs somebody in, links to the current account, or starts a
 *   signup is the caller's job, and is identical for every provider.
 * - The returned email is nullable, because Steam asserts none. A driver that
 *   does supply one fills the field; nothing downstream may assume it is there.
 *
 * Implementations must treat a failed handshake as `SocialAuthenticationFailed`
 * rather than returning a half-populated identity: there is no such thing as a
 * partially authenticated login.
 */
interface SocialProvider
{
    /**
     * The key this driver is addressed by in routes and stored on
     * `social_identities.provider`. Stable — it is persisted data.
     */
    public function key(): string;

    /**
     * The provider's name as a person would recognise it, for buttons and the
     * linked-accounts list.
     */
    public function label(): string;

    /**
     * Send the person to the provider to prove who they are.
     */
    public function redirect(): RedirectResponse;

    /**
     * The verified identity behind an inbound callback.
     *
     * @throws SocialAuthenticationFailed when the callback cannot be trusted —
     *                                    a failed assertion, a replayed or
     *                                    missing nonce, an unparseable id.
     */
    public function identityFromCallback(Request $request): SocialIdentityData;

    /**
     * The credential fields this provider takes, each mapped to the config
     * key of its environment default (#533): Steam
     * `['api_key' => 'services.steam.client_secret']`, Discord
     * `['client_id' => 'services.discord.client_id', 'client_secret' => …]`.
     * The console offers exactly these fields; `SocialProviderSettings`
     * resolves them operator row before environment.
     *
     * @return array<string, string>
     */
    public function credentialConfigKeys(): array;

    /**
     * The fields that must resolve before this provider is offered at all
     * (#533 "available"). Empty when the provider works without any.
     *
     * @return list<string>
     */
    public function requiredCredentials(): array;

    /**
     * The provider's public profile of an identity, for the linked-accounts
     * page (#349), or null where the provider has none.
     */
    public function profileUrl(string $providerUserId): ?string;

    /**
     * Null when nothing has to be registered at the provider (Steam's OpenID
     * realm is the host itself); otherwise how many redirect URLs the
     * provider's portal accepts (Discord: 10) — the console lists the
     * per-host callbacks and warns above the limit.
     */
    public function callbackUrlLimit(): ?int;
}
