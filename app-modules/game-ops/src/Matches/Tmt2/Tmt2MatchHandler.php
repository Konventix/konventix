<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches\Tmt2;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Konventix\GameOps\Chat\ChatLineSanitizer;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Matches\HandlerRejected;
use Konventix\GameOps\Matches\HandlerReport;
use Konventix\GameOps\Matches\HandlerReportKind;
use Konventix\GameOps\Matches\HandlerState;
use Konventix\GameOps\Matches\HandlerUnavailable;
use Konventix\GameOps\Matches\MatchHandler;
use Konventix\GameOps\Matches\MatchSide;
use Konventix\GameOps\Matches\MatchSpec;
use Konventix\GameOps\Matches\SayOutcome;
use Konventix\GameOps\Matches\WebhookTarget;
use Konventix\GameOps\Metrics\GameOpsMetrics;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Servers\ServerCredentials;
use Konventix\GameOps\Servers\ServerEndpoint;
use Konventix\Platform\Observability\UnrecordedBodies;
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

    /**
     * Listed match states in which TMT2 still accepts a new team or pool.
     * TMT2 knows exactly ELECTION, MATCH_MAP and FINISHED (common/types/match.ts,
     * `MatchStates`; a new match starts in ELECTION, backend/src/match.ts). The
     * maps are not played yet in ELECTION only. Anything else, including a
     * state we do not know, counts as running: such a match is never PATCHed.
     */
    private const array PRE_ELECTION_STATES = ['ELECTION'];

    public function connectionKind(): ConnectionKind
    {
        return ConnectionKind::Tmt2;
    }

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

        // A name that filters down to nothing is no map; the size check runs
        // on what is actually sent.
        $mapPool = array_values(array_filter(
            array_map(Tmt2Text::mapName(...), $spec->mapPool),
            static fn (string $map): bool => $map !== '',
        ));

        try {
            $steps = ElectionSteps::for($spec->bestOf, count($mapPool));
        } catch (InvalidArgumentException $exception) {
            throw new HandlerRejected($exception->getMessage());
        }

        [$teamA, $teamB] = $spec->sides;

        // A retry after a lost answer must not create a second match on the
        // same server: TMT2 may have created the first one already.
        $desired = [
            'mapPool' => $mapPool,
            'teamA' => $this->team($teamA, 'Team 1'),
            'teamB' => $this->team($teamB, 'Team 2'),
            'electionSteps' => $steps,
        ];
        $existing = $this->reuseExistingMatch($connection, $spec, $server, $webhook, $desired);

        if ($existing !== null) {
            return $existing;
        }

        $response = $this->send($connection, 'POST', '/api/matches', [
            'passthrough' => $spec->sessionId,
            ...$desired,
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
            ...$this->rconCommands($spec),
        ]);

        $id = $response->json('id');

        if (! is_string($id) || $id === '') {
            throw new HandlerRejected('TMT2 created the match but answered without an id.');
        }

        return $id;
    }

    /**
     * The match an earlier, unanswered `configure()` left behind (TMT2 lists
     * matches by passthrough, which is the session id). A live match of this
     * session on this very server is reused and handed the new webhook
     * headers, because a retry issues a new session token; every other live
     * match of the session (an extra duplicate, or one still on an earlier
     * attempt's server) is stopped. Null when there is nothing to reuse.
     *
     * @param  array<string, mixed>  $desired  teams, pool and election steps we would create the match with
     */
    private function reuseExistingMatch(GameOpsConnection $connection, MatchSpec $spec, ServerEndpoint $server, WebhookTarget $webhook, array $desired): ?string
    {
        $listed = $this->send($connection, 'GET', '/api/matches', query: ['passthrough' => $spec->sessionId])->json();

        $open = [];

        foreach (is_array($listed) ? $listed : [] as $match) {
            if (is_array($match)
                && ($match['passthrough'] ?? null) === $spec->sessionId
                && is_string($match['id'] ?? null) && $match['id'] !== ''
                && ($match['isStopped'] ?? false) !== true
                && ($match['state'] ?? null) !== 'FINISHED') {
                $open[] = $match;
            }
        }

        usort($open, static fn (array $x, array $y): int => ($x['createdAt'] ?? 0) <=> ($y['createdAt'] ?? 0));

        $reused = null;
        $reusedMatch = [];

        foreach ($open as $match) {
            $gameServer = is_array($match['gameServer'] ?? null) ? $match['gameServer'] : [];
            $onThisServer = ($gameServer['ip'] ?? null) === $server->host && (int) ($gameServer['port'] ?? 0) === $server->port;

            if ($reused === null && $onThisServer) {
                $reused = (string) $match['id'];
                $reusedMatch = $match;

                continue;
            }

            $this->abort($connection, (string) $match['id']);
        }

        if ($reused !== null) {
            // The roster or the pool may have changed since the first attempt
            // (a reschedule, a retry): a field that differs from what TMT2
            // lists, or that it does not list, is sent again (#424).
            // Only while TMT2 has not begun the election: a match that is
            // already running is never reconfigured, it only gets the new
            // webhook headers (review S3a M1).
            $changed = in_array($reusedMatch['state'] ?? null, self::PRE_ELECTION_STATES, true)
                ? array_filter(
                    $desired,
                    static fn (mixed $value, string $field): bool => ! self::sameConfiguration($field, $value, $reusedMatch[$field] ?? null),
                    ARRAY_FILTER_USE_BOTH,
                )
                : [];

            $this->send($connection, 'PATCH', '/api/matches/'.rawurlencode($reused), [
                ...$changed,
                'webhookUrl' => $webhook->url,
                'webhookHeaders' => $webhook->headers,
            ]);
        }

        return $reused;
    }

    /**
     * Whether a listed match field says what we would send. A team is
     * compared on the keys we set (TMT2 adds its own), its Steam ids as a set.
     */
    private static function sameConfiguration(string $field, mixed $desired, mixed $listed): bool
    {
        if (! is_array($listed)) {
            return false;
        }

        if ($field === 'teamA' || $field === 'teamB') {
            $steamIds = is_array($listed['playerSteamIds64'] ?? null) ? array_map('strval', $listed['playerSteamIds64']) : null;
            $wanted = array_map('strval', $desired['playerSteamIds64']);
            sort($wanted);

            if ($steamIds === null) {
                return false;
            }

            sort($steamIds);

            return ($listed['name'] ?? null) === $desired['name']
                && ($listed['passthrough'] ?? null) === $desired['passthrough']
                && $steamIds === $wanted;
        }

        if ($field === 'mapPool') {
            // A pool is a set: TMT2 may list it in another order.
            $wanted = array_map('strval', $desired);
            $have = array_map('strval', $listed);
            sort($wanted);
            sort($have);

            return $have === $wanted;
        }

        return self::covers($desired, $listed);
    }

    /**
     * Whether `$listed` says everything `$desired` does: arrays compare on the
     * keys we set (TMT2 adds its own), lists keep their order, scalars compare
     * as text so `1` and `"1"` agree.
     */
    private static function covers(mixed $desired, mixed $listed): bool
    {
        if (is_array($desired)) {
            if (! is_array($listed)) {
                return false;
            }

            if (array_is_list($desired) && count($desired) !== count($listed)) {
                return false;
            }

            foreach ($desired as $key => $value) {
                if (! array_key_exists($key, $listed) || ! self::covers($value, $listed[$key])) {
                    return false;
                }
            }

            return true;
        }

        if ($desired === null) {
            return $listed === null;
        }

        return is_scalar($listed) && (string) $desired === (string) $listed;
    }

    public function state(GameOpsConnection $connection, string $handlerMatchId): HandlerState
    {
        $response = $this->send($connection, 'GET', '/api/matches/'.rawurlencode($handlerMatchId), notFoundIsAnAnswer: true);

        if ($response->status() === 404) {
            return new HandlerState(known: false, state: null);
        }

        $state = $response->json('state');
        $state = is_string($state) ? $state : null;

        // Over, but still listed: not a sign of life (final review M3).
        return new HandlerState(
            known: true,
            state: $state,
            finished: $state === 'FINISHED' || $response->json('isStopped') === true,
        );
    }

    /**
     * `GET /api/matches/{id}` of a match TMT2 lists as `FINISHED` (D-GOP-34),
     * built the way TMT2 builds `MATCH_END`: a side's maps won are its
     * finished maps with the higher score plus its `advantage`, the winner
     * is the side with more maps (none on a draw), and `maps` lists the
     * finished maps with their round scores. Sides are keyed by the team
     * `passthrough` (the entrant ULID `configure()` set), so the report needs
     * no slot order; two passthroughs that are missing or equal give null.
     * A match still running, stopped without finishing, or unknown is null.
     */
    public function result(GameOpsConnection $connection, string $handlerMatchId): ?HandlerReport
    {
        $response = $this->send($connection, 'GET', '/api/matches/'.rawurlencode($handlerMatchId), notFoundIsAnAnswer: true);
        $match = $response->json();

        if ($response->status() === 404 || ! is_array($match) || ($match['state'] ?? null) !== 'FINISHED') {
            return null;
        }

        $teamA = is_array($match['teamA'] ?? null) ? $match['teamA'] : [];
        $teamB = is_array($match['teamB'] ?? null) ? $match['teamB'] : [];
        $a = $teamA['passthrough'] ?? null;
        $b = $teamB['passthrough'] ?? null;

        if (! is_string($a) || ! is_string($b) || $a === '' || $b === '' || $a === $b) {
            return null;
        }

        $won = [
            $a => (int) round((float) ($teamA['advantage'] ?? 0)),
            $b => (int) round((float) ($teamB['advantage'] ?? 0)),
        ];
        $maps = [];

        foreach (is_array($match['matchMaps'] ?? null) ? $match['matchMaps'] : [] as $map) {
            if (! is_array($map) || ($map['state'] ?? null) !== 'FINISHED') {
                continue;
            }

            $score = is_array($map['score'] ?? null) ? $map['score'] : [];
            $scoreA = (int) ($score['teamA'] ?? 0);
            $scoreB = (int) ($score['teamB'] ?? 0);
            $maps[] = [
                'name' => is_string($map['name'] ?? null) ? $map['name'] : '',
                'scores' => [$a => $scoreA, $b => $scoreB],
            ];

            if ($scoreA !== $scoreB) {
                $won[$scoreA > $scoreB ? $a : $b]++;
            }
        }

        return new HandlerReport(
            kind: HandlerReportKind::MatchEnd,
            scores: $won,
            winnerEntrantId: $this->winner(null, $a, $b, $won),
            maps: $maps,
            occurredAt: CarbonImmutable::now()->utc(),
        );
    }

    public function abort(GameOpsConnection $connection, string $handlerMatchId): void
    {
        $this->send($connection, 'DELETE', '/api/matches/'.rawurlencode($handlerMatchId), notFoundIsAnAnswer: true);
    }

    /**
     * `POST /api/matches/{id}/server/rcon` with exactly one command,
     * `say <line>` (TMT2 OpenAPI 2.0.0, operation `Rcon`), on the brand's
     * TMT2 connection the caller hands over — same client, timeouts and no redirects as every
     * other call. The line is sanitised here too, whatever the caller did:
     * this is the last place before rcon. Neither the line nor TMT2's answer
     * reaches a log or an exception: `send()` names method, path and status
     * only, and every failure — those and anything else the client throws,
     * whose message may quote the request — ends here as `Failed`, unlogged
     * and unreported (the relay job counts it). So it never throws.
     *
     * The guard holds because TMT2 sends the command as UTF-8 and because
     * every caller prefixes `[Web]`/`[Orga] <handle>: ` (see
     * `ChatLineSanitizer` for why `#` and `%` are harmless only then).
     */
    public function say(GameOpsConnection $connection, MatchSession $session, string $line): SayOutcome
    {
        $safe = ChatLineSanitizer::forRcon($line);

        if ($safe === null || $session->handler_match_id === null) {
            return SayOutcome::Unsupported;
        }

        try {
            $this->send($connection, 'POST', '/api/matches/'.rawurlencode($session->handler_match_id).'/server/rcon', ['say '.$safe]);
        } catch (Throwable) {
            return SayOutcome::Failed;
        }

        return SayOutcome::Sent;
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
            $type === 'CHAT' => $this->chat($payload, $occurredAt),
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
     * The mode's server commands as TMT2's `rconCommands` (#806, D-GOP-40).
     * `init` runs once when TMT2 sets the match up, before it loads the first
     * map, which is when a game mode change (`game_mode 2` for Wingman) can
     * take hold; `match` runs before every map start, after TMT2's own match
     * config, so the round format and overtime rule win over its defaults.
     * Nothing is sent for a mode without commands: TMT2's defaults stay.
     *
     * @return array{rconCommands?: array{init: list<string>, match: list<string>}}
     */
    private function rconCommands(MatchSpec $spec): array
    {
        if ($spec->serverCommands === []) {
            return [];
        }

        return ['rconCommands' => ['init' => $spec->serverCommands, 'match' => $spec->serverCommands]];
    }

    /**
     * @return array{name: string, passthrough: string, playerSteamIds64: list<string>}
     */
    private function team(MatchSide $side, string $fallbackName): array
    {
        // Everything a participant chose is filtered here, before TMT2 turns
        // it into rcon commands (`Tmt2Text`).
        return [
            'name' => Tmt2Text::teamName($side->name, $fallbackName),
            'passthrough' => $side->entrantId,
            'playerSteamIds64' => array_values(array_filter($side->steamIds, Tmt2Text::isSteamId(...))),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function matchEnd(array $payload, string $a, string $b, CarbonImmutable $occurredAt): ?HandlerReport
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

        $winner = $this->winner($payload['winnerTeam'] ?? null, $a, $b, $scores);

        // Scores are keyed by slot, the winner by passthrough. When both
        // speak and disagree, the report cannot be oriented, and recording
        // it would advance the bracket with the wrong team: leave it out
        // (the controller queues it as progress, the desk sees a match that
        // never ends).
        if ($winner !== null && $scores[$a] !== $scores[$b] && $winner !== ($scores[$a] > $scores[$b] ? $a : $b)) {
            return null;
        }

        return new HandlerReport(
            kind: HandlerReportKind::MatchEnd,
            scores: $scores,
            winnerEntrantId: $winner,
            maps: $maps,
            occurredAt: $occurredAt,
        );
    }

    /**
     * TMT2's `ChatEvent` (spec A4.1): `player` is null for the console,
     * which is also how TMT2's own `say` (every line Konventix relays) comes
     * back, so the filter can drop it as the loop guard. The SteamID stays
     * inside GameOps; only the job and `RecordHandlerReport` read it.
     *
     * @param  array<string, mixed>  $payload
     */
    private function chat(array $payload, CarbonImmutable $occurredAt): HandlerReport
    {
        $player = is_array($payload['player'] ?? null) ? $payload['player'] : null;

        return new HandlerReport(
            kind: HandlerReportKind::ChatLine,
            scores: [],
            winnerEntrantId: null,
            maps: [],
            occurredAt: $occurredAt,
            chat: [
                'steam_id64' => is_string($player['steamId64'] ?? null) ? $player['steamId64'] : '',
                'player_name' => is_string($player['name'] ?? null) ? $player['name'] : '',
                'message' => is_string($payload['message'] ?? null) ? $payload['message'] : '',
                'team_chat' => ($payload['isTeamChat'] ?? false) === true,
            ],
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
     * `$body` is a JSON object for most calls and a JSON array for rcon
     * (`["say …"]`), hence the wide key type.
     *
     * @param  array<array-key, mixed>|null  $body
     * @param  array<string, string>  $query
     */
    private function send(
        GameOpsConnection $connection,
        string $method,
        string $path,
        ?array $body = null,
        bool $notFoundIsAnAnswer = false,
        array $query = [],
    ): Response {
        $options = array_filter(['json' => $body, 'query' => $query], static fn (?array $value): bool => $value !== null && $value !== []);

        try {
            $response = $this->client($connection)->send($method, $path, $options);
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
            ->withAttributes([GameOpsMetrics::PROVIDER_ATTRIBUTE => 'tmt2'])
            // Bodies carry RCON passwords and TMT2's secrets, in lists too:
            // never recorded (SEC-T).
            ->withHeaders(UnrecordedBodies::headers())
            ->withToken((string) $connection->secret('token'))
            ->acceptJson()
            ->asJson()
            // A redirect would resend the body, RCON password included, to
            // whatever host it names.
            ->withoutRedirecting()
            ->connectTimeout(3)
            ->timeout((int) config('game-ops.http_timeout', 10));
    }
}
