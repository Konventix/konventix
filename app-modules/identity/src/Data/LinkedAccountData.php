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
 * A provider gets a row when it is linked, or when linking it is on for this
 * brand (#533 rule 3) — the page shows the ways into this account that exist
 * *and* the ones that could.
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
        /**
         * #533: whether "Connect" is offered — the provider's link switch is
         * on for this brand and nothing is linked yet.
         */
        public readonly bool $canLink = false,
    ) {}

    public static function ofProvider(
        SocialProvider $provider,
        ?SocialIdentity $identity,
        bool $canUnlink,
        bool $canLink = false,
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
            profileUrl: $identity === null ? null : $provider->profileUrl($identity->provider_user_id),
            canLink: $identity === null && $canLink,
        );
    }
}
