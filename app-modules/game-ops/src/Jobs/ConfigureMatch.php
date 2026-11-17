<?php

declare(strict_types=1);

namespace Konventix\GameOps\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Konventix\GameOps\Actions\FailSession;
use Konventix\GameOps\Actions\MarkSessionLive;
use Konventix\GameOps\Actions\ReleaseDeployment;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Jobs\Concerns\HonoursRetryAfter;
use Konventix\GameOps\Matches\HandlerRejected;
use Konventix\GameOps\Matches\HandlerUnavailable;
use Konventix\GameOps\Matches\MatchHandlerResolver;
use Konventix\GameOps\Matches\MatchSide;
use Konventix\GameOps\Matches\MatchSpec;
use Konventix\GameOps\Matches\WebhookTarget;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\PlayerGameAccount;
use Konventix\GameOps\Servers\ProviderMisconfigured;
use Konventix\GameOps\Servers\ProviderRejected;
use Konventix\GameOps\Servers\ProviderUnavailable;
use Konventix\GameOps\Servers\ServerCredentials;
use Konventix\GameOps\Servers\ServerEndpoint;
use Konventix\GameOps\Servers\ServerProviderResolver;
use Konventix\GameOps\Sessions\BrandConnections;
use Konventix\GameOps\Sessions\HandlerWebhookUrl;
use Konventix\GameOps\Sessions\SessionMovedOn;
use Konventix\GameOps\Sessions\SessionWebhookToken;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Throwable;

/**
 * Configures the match on the session's ready server and goes live (spec
 * §6.3). Outside every transaction:
 *
 * 0. The session must still meet its engine's rules (A1, #779): for CS2
 *    exactly two sides (#424), and a map pool that carries the best-of (a
 *    re-announced pool can have shrunk while the server was provisioning);
 *    otherwise the session fails `configure_failed` with the announce-time
 *    detail, the handler is never called and the server waits for the desk
 *    or the reclaim rule.
 * 1. Rosters → SteamID64s from `game_ops_player_accounts`; members without
 *    one fail the session (`missing_game_accounts`) unless the desk chose
 *    "configure anyway".
 * 2. The server: a manual deployment's endpoint and encrypted passwords, or
 *    the lease's endpoint and `GET …/credentials` (only now, only in
 *    memory; the job carries the session id and nothing else).
 * 3. A new webhook token; TMT2 creates and starts the match.
 * 4. `MarkSessionLive` re-checks under lock. If the session moved on in the
 *    meantime, the new TMT2 match is stopped and a server the session no
 *    longer uses goes back (Review Focus 3).
 *
 * Unreachable Spawnpoint or TMT2: retried (3 tries); exhausted, the session
 * fails with `configure_failed`, the lease is kept for the desk.
 *
 * A manual server attached mid-attempt meets this job's overlap lock and its
 * own push is dropped, so an attempt that finds the session on another server
 * (after `SessionMovedOn`, or a rejection of the server it used) pushes
 * itself again with a 10 s delay instead of failing the session. A killed
 * worker's overlap lock lingers at most 300 s, after which the reconcile
 * resumes the session; its re-pushes are deduplicated by the unique lock.
 */
final class ConfigureMatch implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use HonoursRetryAfter, Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $sessionId)
    {
        $this->onQueue('game-ops');
    }

    public function uniqueId(): string
    {
        return $this->sessionId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 20, 60];
    }

    /**
     * `ShouldBeUniqueUntilProcessing` frees its lock the moment a worker takes
     * the job, so the reconcile's resume push (#422) could start a second
     * attempt while the first still talks to TMT2 and make two TMT2 matches
     * on one server. One attempt per session at a time: a second one is
     * dropped, not released (a release would burn one of its three tries),
     * and the reconcile pushes again if the session is still stuck.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->sessionId))->dontRelease()->expireAfter(300)];
    }

    public function handle(ActionDispatcher $dispatcher, ServerProviderResolver $providers, MatchHandlerResolver $handlers): void
    {
        $session = MatchSession::withoutBrandScope()->find($this->sessionId);

        if ($session === null || $session->state !== MatchSessionState::Configuring) {
            return;
        }

        $deployment = $session->currentDeployment();

        if ($deployment === null || $deployment->state !== DeploymentState::Ready) {
            return;
        }

        $system = $dispatcher->as(Actor::system('game-ops:jobs'));
        $handler = $handlers->forSession($session);

        // A game switched to the `manual` engine (D-GOP-28) has no handler to
        // configure; SaveGame keeps that from happening to an open session, so
        // this is the safety net, not a path.
        if ($handler === null) {
            $system->dispatch(FailSession::class, $session, FailureReason::ConfigureFailed, 'This game has no server control, its matches are played by hand.');

            return;
        }

        // The connection the handler names (A4, #782), not a literal TMT2.
        $kind = $handler->connectionKind();
        $tmt2 = BrandConnections::of($session->brand_id, $kind);

        if ($tmt2 === null) {
            $system->dispatch(FailSession::class, $session, FailureReason::ConfigureFailed, 'No '.$kind->label().' connection is configured for this brand.');

            return;
        }

        // The engine's rules again, on what the session holds now (A1, #779).
        $problem = $handlers->engineOf($session)->definition()->problemsWithSession($session);

        if ($problem !== null) {
            $system->dispatch(FailSession::class, $session, FailureReason::ConfigureFailed, $problem);

            return;
        }

        $spec = $this->spec($session, $handlers->engineOf($session)->definition()->accountProvider);

        if (is_string($spec)) {
            $system->dispatch(FailSession::class, $session, FailureReason::MissingGameAccounts, $spec);

            return;
        }

        try {
            [$endpoint, $credentials] = $this->server($providers, $deployment);
            [$token, $hash] = SessionWebhookToken::issue();
            $handlerMatchId = $handler->configure(
                $tmt2,
                $spec,
                $endpoint,
                $credentials,
                new WebhookTarget(HandlerWebhookUrl::for($tmt2, $session->id), [SessionWebhookToken::HEADER => $token]),
            );
        } catch (ProviderMisconfigured|ProviderRejected|HandlerRejected $exception) {
            // A rejection of the server this attempt used says nothing about
            // the one the session moved to meanwhile (a manual attach).
            if ($this->sessionMovedToAnotherServer($session, $deployment)) {
                $this->configureOnTheNewServer($session, $deployment);

                return;
            }

            $system->dispatch(FailSession::class, $session, FailureReason::ConfigureFailed, $exception->getMessage());

            return;
        } catch (ProviderUnavailable $exception) {
            if ($this->releaseAfterProvider($exception)) {
                return;
            }

            throw $exception;
        }

        try {
            $system->dispatch(MarkSessionLive::class, $session, $deployment, $handlerMatchId, $hash, $credentials->serverPassword());
        } catch (SessionMovedOn) {
            // The server first: a failing abort dispatch must not skip it.
            $this->returnServerNoLongerUsed($system, $deployment);
            AbortHandlerMatch::dispatch($session->id, $handlerMatchId);
            $this->configureOnTheNewServer($session, $deployment);
        } catch (Throwable $exception) {
            // Recording the match failed (a database error, a lock timeout):
            // the session has no `handler_match_id`, so a retry would create a
            // second TMT2 match on this server and nothing could stop the
            // first. Stop it now, unless the commit did land before the
            // failure, and let the job's retries or `failed()` take over.
            if (! $this->wentLiveWith($handlerMatchId)) {
                AbortHandlerMatch::dispatch($this->sessionId, $handlerMatchId);
            }

            throw $exception;
        }
    }

    /**
     * Spawnpoint or TMT2 stayed unreachable for every try.
     */
    public function failed(Throwable $exception): void
    {
        $session = MatchSession::withoutBrandScope()->find($this->sessionId);

        // Only a session still waiting for its match: one the desk moved on,
        // or that already went live, is none of this job's business.
        if ($session === null || $session->state !== MatchSessionState::Configuring) {
            return;
        }

        $detail = $exception instanceof ProviderUnavailable || $exception instanceof HandlerUnavailable
            ? $exception->getMessage()
            : 'Configuring the match failed ('.class_basename($exception).').';

        app(ActionDispatcher::class)->as(Actor::system('game-ops:jobs'))
            ->dispatch(FailSession::class, $session, FailureReason::ConfigureFailed, $detail);
    }

    /**
     * The match spec, or why it cannot be built yet (players without a
     * linked account of the engine's provider, counted per side, no names).
     */
    private function spec(MatchSession $session, ?string $accountProvider): MatchSpec|string
    {
        // The engine names the account its handler places players by (A4,
        // #782); an engine that names none needs no accounts.
        /** @var array<string, string> $steam */
        $steam = $accountProvider === null ? [] : PlayerGameAccount::query()
            ->where('provider', $accountProvider)
            ->whereIn('user_id', $session->memberUserIds())
            ->pluck('provider_user_id', 'user_id')
            ->all();

        $sides = [];
        $missing = [];

        foreach ($session->sides as $side) {
            $steamIds = [];
            $absent = 0;

            foreach ($side['member_user_ids'] as $userId) {
                if (isset($steam[$userId])) {
                    $steamIds[] = (string) $steam[$userId];
                } else {
                    $absent++;
                }
            }

            $missing[] = $absent;
            $sides[] = new MatchSide($side['entrant_id'], $side['name'], $steamIds);
        }

        // No account provider, no account to be missing.
        $total = $accountProvider === null ? 0 : array_sum($missing);

        if ($total > 0 && ! $session->allow_missing_accounts) {
            $perSide = implode(', ', array_map(
                static fn (int $count, int $index): string => 'side '.($index + 1).': '.$count,
                $missing,
                array_keys($missing),
            ));

            return "{$total} players have no linked ".ucfirst((string) $accountProvider)." account ({$perSide}).";
        }

        return new MatchSpec($session->id, $sides, $session->best_of, $session->map_pool);
    }

    /**
     * @return array{0: ServerEndpoint, 1: ServerCredentials}
     */
    private function server(ServerProviderResolver $providers, Deployment $deployment): array
    {
        if ($deployment->provider === DeploymentProvider::Manual) {
            $secrets = $deployment->manual_secrets ?? [];

            if (($secrets['rcon_password'] ?? '') === '') {
                throw new ProviderMisconfigured('The manual server has no RCON password.');
            }

            return [
                new ServerEndpoint((string) $deployment->host, (int) $deployment->port, $deployment->tv_port),
                new ServerCredentials($secrets['rcon_password'], (string) ($secrets['server_password'] ?? '')),
            ];
        }

        $spawnpoint = BrandConnections::spawnpoint($deployment->brand_id)
            ?? throw new ProviderMisconfigured('No Spawnpoint connection is configured for this brand.');
        $provider = $providers->for($spawnpoint);
        $leaseId = (string) $deployment->lease_id;

        $endpoint = $deployment->host !== null && $deployment->port !== null
            ? new ServerEndpoint($deployment->host, $deployment->port, $deployment->tv_port)
            : ($provider->status($spawnpoint, $leaseId)->endpoint ?? throw new ProviderRejected('The ready lease has no endpoint.'));

        return [$endpoint, $provider->credentials($spawnpoint, $leaseId)];
    }

    private function wentLiveWith(string $handlerMatchId): bool
    {
        $session = MatchSession::withoutBrandScope()->find($this->sessionId);

        return $session !== null && $session->handler_match_id === $handlerMatchId;
    }

    /**
     * Whether the session's current deployment is no longer the one this attempt used.
     */
    private function sessionMovedToAnotherServer(MatchSession $session, Deployment $attempted): bool
    {
        $current = $session->refresh()->currentDeployment();

        return $current !== null && ! $current->is($attempted);
    }

    /**
     * The session moved to another ready server while this attempt ran (a
     * manual server attached mid-configure): that attach's own push met this
     * attempt's `WithoutOverlapping` lock and was dropped (#422), so push again
     * here, delayed past this job's lock. Only for a different deployment, so
     * it can never loop on the one just attempted.
     */
    private function configureOnTheNewServer(MatchSession $session, Deployment $attempted): void
    {
        $session->refresh();
        $current = $session->currentDeployment();

        if ($session->state === MatchSessionState::Configuring
            && $current !== null
            && $current->state === DeploymentState::Ready
            && ! $current->is($attempted)) {
            self::dispatch($session->id)->delay(10);
        }
    }

    private function returnServerNoLongerUsed(ActionDispatcher $system, Deployment $deployment): void
    {
        $session = MatchSession::withoutBrandScope()->find($this->sessionId);
        $stillUsed = $session !== null
            && ! $session->state->isTerminal()
            && ($session->currentDeployment()?->is($deployment) ?? false);

        if (! $stillUsed) {
            $system->dispatch(ReleaseDeployment::class, $deployment->refresh());
        }
    }
}
