<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Matches\MatchHandlerResolver;
use Konventix\GameOps\Matches\SayOutcome;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\BrandConnections;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Says one already-sanitised line in a session's server (spec A4.2, D-GOP-15
 * dispatcher-only). Reached from `RelayChatLine` as `game-ops:chat-relay`.
 * Changes nothing on the session: a relay that fails is a lost chat line,
 * never a reason to touch the match.
 */
final class SayInMatch implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(MatchSession $session, string $line): SayOutcome
    {
        $handler = app(MatchHandlerResolver::class)->forSession($session);

        // The brand's connection of the kind the handler names; nothing to
        // say it through is `Unsupported` (A4, #782).
        $connection = $handler === null ? null : BrandConnections::of($session->brand_id, $handler->connectionKind());

        return $handler === null || $connection === null ? SayOutcome::Unsupported : $handler->say($connection, $session, $line);
    }
}
