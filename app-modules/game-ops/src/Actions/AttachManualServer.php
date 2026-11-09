<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Data\ManualServerInput;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Events\GameOpsActionRecorded;
use Konventix\GameOps\Jobs\AbortHandlerMatch;
use Konventix\GameOps\Jobs\ConfigureMatch;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Servers\StaticServerUsage;
use Konventix\GameOps\Sessions\IllegalSessionTransition;
use Konventix\GameOps\Sessions\SessionTransitions;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The desk runs the match on a hand-run server (D-GOP-05, spec §6.3): any
 * Spawnpoint deployment of the session goes back, the manual server becomes
 * the current deployment (ready, its passwords encrypted on the row), and
 * TMT2 is configured on it. Not on a live or finished session: a live match
 * that lost its server is `failed` first (lease expired, handler lost).
 *
 * The server is either typed (`$input`) or picked from the brand's catalogue
 * (`$staticServerId`, spec B12): the catalogue's host, port, TV port and
 * secrets are copied here, server-side — the browser sends only the id and
 * never holds a password. A catalogue server that is disabled, a fun server
 * (D-GOP-27: its own chat is Konventix's and TMT2 never manages it), of another
 * brand or game, without an RCON password, or held by another match's
 * non-terminal deployment is refused before anything is released, so a
 * refusal leaves the session exactly as it was. The server row is locked
 * after the session (the order `DeleteStaticServer` respects), which makes
 * the check final; the partial unique index on deployments backs it.
 *
 * Audited as `game-ops.session-manual-server-attached` (#751): the address, the
 * catalogue server's id when there is one, never a password.
 */
final class AttachManualServer implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(MatchSession $session, ?ManualServerInput $input = null, ?string $staticServerId = null): Deployment
    {
        if (($input === null) === ($staticServerId === null)) {
            throw new InvalidArgumentException('Attach either typed server details or one catalogue server.');
        }

        return DB::transaction(function () use ($session, $input, $staticServerId): Deployment {
            $session = $this->lockSession($session);

            if ($session->state === MatchSessionState::Live || $session->state->isTerminal()) {
                throw IllegalSessionTransition::between($session->state, MatchSessionState::Configuring);
            }

            $endpoint = $staticServerId !== null
                ? $this->catalogueEndpoint($session, $staticServerId)
                : $this->typedEndpoint($input);

            $current = $session->currentDeployment();

            if ($current !== null) {
                app(ReleaseDeployment::class)->handle($current);
            }

            $deployment = new Deployment;
            $deployment->forceFill([
                'brand_id' => $session->brand_id,
                'match_session_id' => $session->id,
                'provider' => DeploymentProvider::Manual,
                'attempt' => $session->attempt,
                'state' => DeploymentState::Ready,
                ...$endpoint,
            ])->save();

            if ($session->state !== MatchSessionState::Configuring) {
                SessionTransitions::move($session, MatchSessionState::Configuring);
            }

            // A TMT2 match left from a lost server is stopped, like a retry's:
            // the new server gets a new match and a new webhook token.
            if ($session->handler_match_id !== null) {
                AbortHandlerMatch::dispatch($session->id, $session->handler_match_id)->afterCommit();
            }

            $session->forceFill([
                'handler_match_id' => null,
                'webhook_token_hash' => null,
                'handler_misses' => 0,
                'failure_reason' => null,
                'failure_detail' => null,
                'failed_at' => null,
            ])->save();

            ConfigureMatch::dispatch($session->id)->afterCommit();
            AfterCommit::dispatch(new GameOpsActionRecorded('game-ops.session-manual-server-attached', (string) $session->getKey(), (string) $session->brand_id, [
                'host' => $endpoint['host'],
                'port' => $endpoint['port'],
                'static_server_id' => $endpoint['static_server_id'],
            ]));

            return $deployment;
        });
    }

    /**
     * @return array{host: string, port: int, tv_port: int|null, manual_secrets: array<string, string|null>, static_server_id: null}
     */
    private function typedEndpoint(?ManualServerInput $input): array
    {
        assert($input !== null);

        return [
            'host' => $input->host,
            'port' => $input->port,
            'tv_port' => null,
            'manual_secrets' => ['rcon_password' => $input->rconPassword, 'server_password' => $input->serverPassword],
            'static_server_id' => null,
        ];
    }

    /**
     * The catalogue server's address and secrets, after the checks (see the
     * class comment). Errors are on `staticServerId`, the desk dialog's field.
     *
     * @return array{host: string, port: int, tv_port: int|null, manual_secrets: array<string, string|null>, static_server_id: string}
     */
    private function catalogueEndpoint(MatchSession $session, string $staticServerId): array
    {
        /** @var StaticServer|null $server */
        $server = StaticServer::withoutBrandScope()->lockForUpdate()->find($staticServerId);

        if ($server === null
            || $server->brand_id !== $session->brand_id
            || ! $server->is_enabled
            || $server->kind !== ServerKind::Cs2
            || $server->is_fun_server
            || ($server->game_id !== null && $server->game_id !== $session->game_id)) {
            throw ValidationException::withMessages([
                'staticServerId' => __('This server is not available for this match.'),
            ]);
        }

        if (! $server->hasSecret('rcon_password')) {
            throw ValidationException::withMessages([
                'staticServerId' => __('This server has no RCON password stored. Add it under Game servers.'),
            ]);
        }

        $busy = StaticServerUsage::busyDeployment((string) $server->getKey(), (string) $session->getKey());

        if ($busy !== null) {
            $holder = MatchSession::withoutBrandScope()->find($busy->match_session_id);

            throw ValidationException::withMessages([
                'staticServerId' => __('This server is in use by :match.', [
                    'match' => $holder === null ? '—' : (StaticServerUsage::label($holder->sides) ?? '—'),
                ]),
            ]);
        }

        return [
            'host' => $server->host,
            'port' => $server->port,
            'tv_port' => $server->tv_port,
            'manual_secrets' => [
                'rcon_password' => $server->secret('rcon_password'),
                'server_password' => $server->secret('server_password'),
            ],
            'static_server_id' => (string) $server->getKey(),
        ];
    }
}
