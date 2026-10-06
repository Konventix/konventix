<?php

declare(strict_types=1);

namespace Konventix\Community\Presence;

/**
 * An opaque handle for one person in one room's presence list.
 *
 * ADR-0064 keeps account ids out of the list: it is display only. A live
 * list still needs to say *which* row a join, a status flip or a leave is
 * about, and two people can share a display name. The ref is an HMAC of
 * room and account under the application key, cut to 16 hex characters:
 * stable for a room (so a client can key its rows and apply a delta), the
 * same person looks different in every room, and nobody can turn it back
 * into an account id or compute it for an id they guessed.
 */
final class PresenceRef
{
    public static function of(string $roomId, string $userId): string
    {
        return substr(hash_hmac('sha256', $roomId.'|'.$userId, (string) config('app.key')), 0, 16);
    }
}
