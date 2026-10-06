<?php

declare(strict_types=1);

namespace Konventix\Identity\Events;

/**
 * A provider identity that is linked to an account right now, restated for
 * backfill. `identity:announce-social-identities` emits it once for every
 * `social_identities` row, so that a read model built after the link was made
 * can learn about the link. The first consumer is Competition's
 * `competition_linked_identities`, used by the Steam signup rule (competition
 * design §5.6).
 *
 * This is its own event rather than a replay of `SocialIdentityLinked`,
 * because that event is an `AuditableEvent`. Re-emitting it would write one
 * "a Steam account was linked" entry per identity into Compliance's audit
 * trail, dated to the replay. That trail is exactly where an account holder
 * looks for a key they did not add. The same reasoning produced
 * `RegistrationOwnershipAnnounced` and `AdmissionOwnershipAnnounced`.
 * **Only a projection may ever listen to it.**
 *
 * It carries `providerUserId` since GameOps 0.20.0, widened on purpose for
 * the one consumer that needs it: GameOps' `game_ops_player_accounts`, the
 * SteamID64s a match handler configures a server with (GameOps design
 * §4.3). Nullable, so an announcement built without it stays valid; every
 * other consumer ignores it.
 *
 * Scalars only (ADR-0004).
 */
final readonly class SocialIdentityAnnounced
{
    public function __construct(
        public string $userId,
        public string $provider,
        public string $linkedAt,
        public ?string $providerUserId = null,
    ) {}
}
