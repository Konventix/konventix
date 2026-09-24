<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Social\SocialProvider;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One provider as the linked-accounts page sees it (ADR-0009: the shape the
 * page reads and its TypeScript type come from here, never from a hand-written
 * interface or an inline `->map()` in the controller).
 *
 * Every registered provider gets a row, linked or not — the page's job is to
 * show the ways into this account that exist *and* the ones that could.
 *
 * `providerUserId` travels since #349. An identity without a nickname — an
 * Eventula import, a login from before the nickname was copied — read only
 * "Connected", and nobody could tell which Steam account was attached. The
 * identifier is the account holder's own, shown to them alone on their own
 * settings page, with a link to the provider's public profile of it.
 */
#[TypeScript]
final class LinkedAccountData extends Data
{
    public function __construct(
        public readonly string $provider,
        public readonly string $label,
        public readonly bool $linked,
        public readonly ?string $nickname,
        public readonly ?string $avatarUrl,
        public readonly ?string $linkedAt,
        /**
         * Whether unlinking this is allowed at all. False when it is the only
         * way into the account — see `Actions\UnlinkSocialIdentity`.
         */
        public readonly bool $canUnlink,
        /** The provider's id for the person, e.g. the SteamID64 (#349). */
        public readonly ?string $providerUserId,
        /** The provider's public profile of that id, where it has one. */
        public readonly ?string $profileUrl,
    ) {}

    public static function ofProvider(
        SocialProvider $provider,
        ?SocialIdentity $identity,
        bool $canUnlink,
    ): self {
        return new self(
            provider: $provider->key(),
            label: $provider->label(),
            linked: $identity !== null,
            nickname: $identity?->nickname,
            avatarUrl: $identity?->avatar_url,
            // ISO 8601 with the offset (#243): the page renders it in the
            // reader's own zone, and an offsetless string would be read as
            // their local clock and shifted a second time.
            linkedAt: $identity?->linked_at->toIso8601String(),
            canUnlink: $identity !== null && $canUnlink,
            providerUserId: $identity?->provider_user_id,
            profileUrl: $identity === null ? null : self::profileUrlOf($provider->key(), $identity->provider_user_id),
        );
    }

    /**
     * Steam is the only provider, and `SocialProvider` has no place yet for
     * facts about a provider's public pages. The next provider moves this
     * onto the contract rather than growing the match.
     */
    private static function profileUrlOf(string $provider, string $providerUserId): ?string
    {
        return match ($provider) {
            'steam' => 'https://steamcommunity.com/profiles/'.rawurlencode($providerUserId),
            default => null,
        };
    }
}
