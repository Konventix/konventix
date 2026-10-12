<?php

declare(strict_types=1);

namespace App\Observability;

use Illuminate\Database\DatabaseManager;
use Laravel\Octane\Events\RequestReceived;

/**
 * Octane `RequestReceived` listener (config/octane.php): an Octane worker
 * keeps its database connections across requests, and with them the running
 * total `whenQueryingForLongerThan` compares against. Resetting it here makes
 * `db.slow_request_queries` a per-request measure (`QueryLogging`).
 */
final class ResetQueryDuration
{
    public function handle(RequestReceived $event): void
    {
        QueryLogging::resetQueryDuration($event->sandbox->make(DatabaseManager::class));
    }
}
