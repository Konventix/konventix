<?php

declare(strict_types=1);

namespace Konventix\Competition\Teams;

/**
 * What somebody typed as an invite code, normalized (design §5.2): people
 * paste codes with spaces, with dashes, and in lower case. That is all there
 * is to forgive. A class of its own so the join page can normalize a
 * prefilled code without calling a model (ADR-0015 step 4, R27);
 * `CompetitionTeam::normalizeInviteCode()` delegates here.
 */
final class InviteCode
{
    public static function normalize(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }
}
