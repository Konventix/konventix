<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches;

use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Servers\ServerCredentials;
use Konventix\GameOps\Servers\ServerEndpoint;

/**
 * What runs a match on a server (spec §5.2, D-GOP-06). TMT2 starts a match
 * when it is created, so there is no separate start; results arrive by
 * webhook, so there is no getResult. Errors: `HandlerUnavailable` (retry),
 * `HandlerRejected` (no retry).
 */
interface MatchHandler
{
    /** Creates and starts the match; returns the handler's match id. */
    public function configure(GameOpsConnection $connection, MatchSpec $spec, ServerEndpoint $server, ServerCredentials $credentials, WebhookTarget $webhook): string;

    /** A cheap liveness probe; a successful answer counts as a handler sign. */
    public function state(GameOpsConnection $connection, string $handlerMatchId): HandlerState;

    /** Stops the match; an unknown id is success. */
    public function abort(GameOpsConnection $connection, string $handlerMatchId): void;

    /**
     * Normalises one webhook body; null for event types GameOps does not use.
     * `$sideEntrantIds` are the entrant ULIDs in slot order: TMT2 reports
     * per-side numbers as team A and team B only.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $sideEntrantIds
     */
    public function parseWebhook(array $payload, array $sideEntrantIds): ?HandlerReport;

    /**
     * Says one line in the match's server chat (spec A4.2). The handler
     * sanitises again (`ChatLineSanitizer`); it never throws — a refusal or
     * an outage is `Failed`, nothing to say it through is `Unsupported`.
     */
    public function say(MatchSession $session, string $line): SayOutcome;
}
