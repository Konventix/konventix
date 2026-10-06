<?php

declare(strict_types=1);

namespace Konventix\GameOps\Enums;

use Konventix\Platform\Permissions\DeclaresOperatorOnlyCapabilities;

/**
 * GameOps' capabilities (ADR-0013, design §10). Roles that grant them are
 * per-brand data; `permissions:sync` materialises the rows from this enum.
 *
 * `ManageConnections` is the most sensitive capability in the module: it
 * writes the credentials that lease real servers and run real matches, and
 * points them at an endpoint. It is operator-only (#163, D-CON-05): a brand
 * role holding it could repoint a connection at its own host and have the
 * stored secret sent there (final review M1).
 *
 * `ManageServers` (B12) is the static server catalogue. It is brand-grantable
 * and in the default role: a catalogue entry holds the RCON and join
 * passwords of the brand's own servers. A changed address clears a blank
 * secret field (`SaveStaticServer`), the connections' endpoint rule.
 */
enum Permission: string implements DeclaresOperatorOnlyCapabilities
{
    case ManageCatalogue = 'game-ops.manage-catalogue';
    case ManageConnections = 'game-ops.manage-connections';
    case ManageServers = 'game-ops.manage-servers';
    case ViewSessions = 'game-ops.view-sessions';
    case OperateSessions = 'game-ops.operate-sessions';

    /**
     * Cases only the operator may hold (#163, D-CON-05): never in a brand
     * default role, refused on any brand-scoped role.
     */
    public static function operatorOnly(): array
    {
        return [self::ManageConnections];
    }
}
