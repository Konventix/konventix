<?php

declare(strict_types=1);

namespace Konventix\GameOps\Enums;

/**
 * GameOps' capabilities (ADR-0013, design §10). Roles that grant them are
 * per-brand data; `permissions:sync` materialises the rows from this enum.
 *
 * `ManageConnections` is the most sensitive capability in the module: it
 * writes the credentials that lease real servers and run real matches.
 */
enum Permission: string
{
    case ManageCatalogue = 'game-ops.manage-catalogue';
    case ManageConnections = 'game-ops.manage-connections';
    case ViewSessions = 'game-ops.view-sessions';
    case OperateSessions = 'game-ops.operate-sessions';
}
