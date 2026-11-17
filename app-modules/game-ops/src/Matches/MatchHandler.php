<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches;

use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Servers\ServerCredentials;
use Konventix\GameOps\Servers\ServerEndpoint;

/**
 * What runs a match on a server (spec §5.2, D-GOP-06). TMT2 starts a match
 * when it is created, so there is no separate start. Results arrive by
 * webhook; `result()` reads a finished match when that webhook was lost
 * (D-GOP-34, amending D-GOP-06). Errors: `HandlerUnavailable` (retry),
 * `HandlerRejected` (no retry).
 */
interface MatchHandler
{
    /**
     * Which of a brand's connections this handler talks through (A4, #782).
     * The callers that hold no handler call (the job that configures, the
     * reconcile probe, the abort, the chat relay, the console's connection
     * test) look the brand's connection up by this kind and never name a
     * handler's system themselves.
     */
    public function connectionKind(): ConnectionKind;

    /**
     * The console's "Test connection" for a connection of this handler's
     * kind: the credentials against an endpoint that needs them, nothing
     * written. Never throws; the words are the vocabulary
     * `ConnectionTestData` renders.
     *
     * @return 'ok'|'unauthorized'|'unreachable'|'failed'
     */
    public function probe(GameOpsConnection $connection): string;

    /** Creates and starts the match; returns the handler's match id. */
    public function configure(GameOpsConnection $connection, MatchSpec $spec, ServerEndpoint $server, ServerCredentials $credentials, WebhookTarget $webhook): string;

    /** A cheap liveness probe; a successful answer counts as a handler sign. */
    public function state(GameOpsConnection $connection, string $handlerMatchId): HandlerState;

    /**
     * The result of a match the handler lists as finished, as the
     * `match_end` report its webhook would have carried: scores (maps won)
     * keyed by the entrant ids the match was configured with. Null while the
     * match is not finished (still running, stopped, unknown) or when its
     * answer cannot be oriented onto two sides. Read by the reconcile when the
     * probe sees a finished match whose session is still live (D-GOP-34).
     */
    public function result(GameOpsConnection $connection, string $handlerMatchId): ?HandlerReport;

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
     * an outage is `Failed`, nothing to say it through is `Unsupported`. The
     * caller hands over the brand's connection of `connectionKind()`, like
     * every other call here.
     */
    public function say(GameOpsConnection $connection, MatchSession $session, string $line): SayOutcome;
}
