<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches\Tmt2;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Konventix\GameOps\Matches\HandlerRejected;
use Konventix\GameOps\Matches\HandlerReport;
use Konventix\GameOps\Matches\HandlerReportKind;
use Konventix\GameOps\Matches\HandlerState;
use Konventix\GameOps\Matches\HandlerUnavailable;
use Konventix\GameOps\Matches\MatchHandler;
use Konventix\GameOps\Matches\MatchSide;
use Konventix\GameOps\Matches\MatchSpec;
use Konventix\GameOps\Matches\WebhookTarget;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Servers\ServerCredentials;
use Konventix\GameOps\Servers\ServerEndpoint;
use Throwable;

/**
 * CS2 matches through TMT2's REST API (spec §6.4, §7.2, D-GOP-06), on the
 * terms Spawnpoint's guide §4.6 sets: the server is always passed
 * explicitly (never TMT2's own pool), `matchEndAction` is `NONE` because
 * `QUIT_SERVER` looks like a crash to Agones and fails the lease, and
 * `tmtLogAddress` stays unset (TMT2's cluster-wide value is the one the
 * game server pods can reach). `MATCH_STOP` is reported as `Stopped`, which
 * GameOps answers by releasing the lease.
 *
 * TMT2 starts supervising a match the moment it is created, so `configure()`
 * is also the start. Sides are identified by the team `passthrough` (the
 * entrant ULID) and by slot order — team A is slot 1 — never by a name.
 *
 * **Nothing TMT2 answers reaches an exception message.** The request
 * carries the RCON password and the connection's bearer token, and a TMT2
 * error body may echo either back (Review Focus #4). So no call uses
 * `->throw()` — Laravel's `RequestException` quotes the response body — and
 * every failure is rebuilt here from the method, the path and the status
 * only. The messages end up in `failure_detail` and the logs, so they say
 * what an operator needs and nothing more.
 */
final class Tmt2MatchHandler implements MatchHandler
{
    /**
     * TMT2 webhook types that only prove the match is alive (spec §6.5).
     *
     * @var list<string>
     */
    private const array PROGRESS_TYPES = [
        'ROUND_END',
        'MAP_START',
        'KNIFE_END',
        'ELECTION_MAP_STEP',
        'ELECTION_SIDE_STEP',
        'MAP_ELECTION_END',
        'MATCH_CREATE',
        'MATCH_UPDATE',
    ];

    public function configure(
        GameOpsConnection $connection,
        MatchSpec $spec,
        ServerEndpoint $server,
        ServerCredentials $credentials,
        WebhookTarget $webhook,
    ): string {
        if (count($spec->sides) !== 2) {
            throw new HandlerRejected('TMT2 plays exactly two sides; this match has '.count($spec->sides).'.');
        }

        try {
            $steps = ElectionSteps::for($spec->bestOf, count($spec->mapPool));
        } catch (InvalidArgumentException $exception) {
            throw new HandlerRejected($exception->getMessage());
        }

        [$teamA, $teamB] = $spec->sides;

        $response = $this->send($connection, 'POST', '/api/matches', [
            'passthrough' => $spec->sessionId,
            'mapPool' => $spec->mapPool,
            'teamA' => $this->team($teamA),
            'teamB' => $this->team($teamB),
            'electionSteps' => $steps,
            'gameServer' => [
                'ip' => $server->host,
                'port' => $server->port,
                'rconPassword' => $credentials->rconPassword(),
            ],
            'webhookUrl' => $webhook->url,
            'webhookHeaders' => $webhook->headers,
            'mode' => 'SINGLE',
            'canClinch' => true,
            'matchEndAction' => 'NONE',
        ]);

        $id = $response->json('id');

        if (! is_string($id) || $id === '') {
            throw new HandlerRejected('TMT2 created the match but answered without an id.');
        }

        return $id;
    }

    public function state(GameOpsConnection $connection, string $handlerMatchId): HandlerState
    {
        $response = $this->send($connection, 'GET', '/api/matches/'.rawurlencode($handlerMatchId), notFoundIsAnAnswer: true);

        if ($response->status() === 404) {
            return new HandlerState(known: false, state: null);
        }

        $state = $response->json('state');

        return new HandlerState(known: true, state: is_string($state) ? $state : null);
    }

    public function abort(GameOpsConnection $connection, string $handlerMatchId): void
    {
        $this->send($connection, 'DELETE', '/api/matches/'.rawurlencode($handlerMatchId), notFoundIsAnAnswer: true);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $sideEntrantIds
     */
    public function parseWebhook(array $payload, array $sideEntrantIds): ?HandlerReport
    {
        $type = $payload['type'] ?? null;

        if (! is_string($type) || count($sideEntrantIds) !== 2) {
            return null;
        }

        $occurredAt = $this->occurredAt($payload['timestamp'] ?? null);
        [$a, $b] = $sideEntrantIds;

        return match (true) {
            $type === 'MATCH_END' => $this->matchEnd($payload, $a, $b, $occurredAt),
            $type === 'MATCH_STOP' => new HandlerReport(
                kind: HandlerReportKind::Stopped,
                scores: [],
                winnerEntrantId: null,
                maps: [],
                occurredAt: $occurredAt,
            ),
            $type === 'MAP_END' => new HandlerReport(
                kind: HandlerReportKind::MapEnd,
                scores: [],
                winnerEntrantId: $this->winner($payload['winnerTeam'] ?? null, $a, $b, null),
                maps: [$this->map($payload, $a, $b)],
                occurredAt: $occurredAt,
            ),
            in_array($type, self::PROGRESS_TYPES, true) => new HandlerReport(
                kind: HandlerReportKind::Progress,
                scores: [],
                winnerEntrantId: null,
                maps: [],
                occurredAt: $occurredAt,
            ),
            default => null,
        };
    }

    /**
     * The console's "Test connection" for a TMT2 connection (spec §11): the
     * token against an endpoint that needs it, nothing written.
     *
     * @return 'ok'|'unauthorized'|'unreachable'|'failed'
     */
    public function probe(GameOpsConnection $connection): string
    {
        try {
            $response = $this->client($connection)->get('/api/matches');
        } catch (ConnectionException) {
            return 'unreachable';
        }

        return match (true) {
            $response->successful() => 'ok',
            in_array($response->status(), [401, 403], true) => 'unauthorized',
            default => 'failed',
        };
    }

    /**
     * @return array{name: string, passthrough: string, playerSteamIds64: list<string>}
     */
    private function team(MatchSide $side): array
    {
        return [
            'name' => $side->name,
            'passthrough' => $side->entrantId,
            'playerSteamIds64' => $side->steamIds,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function matchEnd(array $payload, string $a, string $b, CarbonImmutable $occurredAt): HandlerReport
    {
        // `wonMaps*` are doubles in TMT2's schema (a map advantage can be
        // fractional in theory); Competition stores integer scores.
        $scores = [
            $a => (int) round((float) ($payload['wonMapsTeamA'] ?? 0)),
            $b => (int) round((float) ($payload['wonMapsTeamB'] ?? 0)),
        ];

        $maps = [];

        foreach (is_array($payload['mapResults'] ?? null) ? $payload['mapResults'] : [] as $result) {
            if (is_array($result)) {
                $maps[] = $this->map($result, $a, $b);
            }
        }

        return new HandlerReport(
            kind: HandlerReportKind::MatchEnd,
            scores: $scores,
            winnerEntrantId: $this->winner($payload['winnerTeam'] ?? null, $a, $b, $scores),
            maps: $maps,
            occurredAt: $occurredAt,
        );
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array{name: string, scores: array<string, int>}
     */
    private function map(array $result, string $a, string $b): array
    {
        return [
            'name' => is_string($result['mapName'] ?? null) ? $result['mapName'] : '',
            'scores' => [
                $a => (int) ($result['scoreTeamA'] ?? 0),
                $b => (int) ($result['scoreTeamB'] ?? 0),
            ],
        ];
    }

    /**
     * The winner's passthrough when it names one of the two sides; else, for
     * a match result, the side with more maps; else nobody (a draw).
     *
     * @param  array<string, int>|null  $scores
     */
    private function winner(mixed $winnerTeam, string $a, string $b, ?array $scores): ?string
    {
        $passthrough = is_array($winnerTeam) ? ($winnerTeam['passthrough'] ?? null) : null;

        if ($passthrough === $a || $passthrough === $b) {
            return $passthrough;
        }

        if ($scores === null || $scores[$a] === $scores[$b]) {
            return null;
        }

        return $scores[$a] > $scores[$b] ? $a : $b;
    }

    private function occurredAt(mixed $timestamp): CarbonImmutable
    {
        if (is_string($timestamp) && $timestamp !== '') {
            try {
                return CarbonImmutable::parse($timestamp)->utc();
            } catch (Throwable) {
                // A malformed timestamp is not worth refusing a report for.
            }
        }

        return CarbonImmutable::now()->utc();
    }

    /**
     * @param  array<string, mixed>|null  $body
     */
    private function send(
        GameOpsConnection $connection,
        string $method,
        string $path,
        ?array $body = null,
        bool $notFoundIsAnAnswer = false,
    ): Response {
        try {
            $response = $this->client($connection)->send($method, $path, $body === null ? [] : ['json' => $body]);
        } catch (ConnectionException) {
            throw new HandlerUnavailable("TMT2 did not answer {$method} {$path}.");
        }

        $status = $response->status();

        if ($response->successful() || ($notFoundIsAnAnswer && $status === 404)) {
            return $response;
        }

        if ($response->serverError() || in_array($status, [408, 429], true)) {
            throw new HandlerUnavailable("TMT2 failed {$method} {$path} with status {$status}.");
        }

        if (in_array($status, [401, 403], true)) {
            throw new HandlerRejected("TMT2 refused the token ({$status}).");
        }

        throw new HandlerRejected("TMT2 rejected {$method} {$path} with status {$status}.");
    }

    private function client(GameOpsConnection $connection): PendingRequest
    {
        return Http::baseUrl(rtrim($connection->base_url, '/'))
            ->withToken((string) $connection->secret('token'))
            ->acceptJson()
            ->asJson()
            ->connectTimeout(3)
            ->timeout((int) config('game-ops.http_timeout', 10));
    }
}
