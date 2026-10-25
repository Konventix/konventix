<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Competition;

use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Models\Event;
use Konventix\GameOps\Actions\AbandonSession;
use Konventix\GameOps\Actions\AttachManualServer;
use Konventix\GameOps\Actions\MarkSessionLive;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Servers\StaticServerUsage;
use Konventix\GameOps\Sessions\SessionTransitions;
use Konventix\GameOps\Sessions\SessionWebhookToken;

/**
 * The live edition's GameOps sessions (STORY.md: "GameOps sessions linked to
 * real matches (one live on a static server, one waiting, one failed)
 * without reaching real game servers").
 *
 * Every session here was made by GameOps itself: a CS2 match timed with
 * both sides announces `MatchScheduled`, and `UpsertSessionOnMatchScheduled`
 * opens a `waiting` session for it — the waiting one is simply a match timed
 * for tomorrow, past the mode's lead window. The other two are taken on
 * from there:
 *
 * - **Failed**: the desk attaches a catalogue server (`AttachManualServer`),
 *   and the configure job finds no TMT2 connection for the brand and fails
 *   the session `configure_failed` — locally, before any network call.
 *   Competition shows the failure on the match.
 * - **Live**: the same attach would end the same way, because the showcase
 *   has no TMT2 to configure a match on. So the attach is written the way
 *   `AttachManualServer` writes it — a ready manual deployment carrying the
 *   catalogue server's address and secrets, the session moved to
 *   `configuring` through GameOps' own `SessionTransitions` — without
 *   queueing the configure job, and `MarkSessionLive` then records the
 *   match as TMT2 would have accepted it. That Action announces
 *   `MatchSessionLive`, so Competition stores the connect details and
 *   starts the match. The handler id is a placeholder no handler knows;
 *   with no TMT2 connection the reconcile never probes it and, after
 *   `unhealthy_after_minutes`, flags the session unhealthy (a flag, it stays
 *   live).
 *
 * A session that is not where this expects it (the scheduler was faster, a
 * re-run) is left alone with a note.
 */
final class ShowcaseGameSessions
{
    public function failOnServer(ShowcaseContext $context, CompetitionMatch $match, string $serverName): void
    {
        [$session, $server] = $this->sessionAndServer($context, $match, $serverName);

        if ($session === null || $server === null) {
            return;
        }

        $context->as('game-ops')->dispatch(AttachManualServer::class, $session, null, (string) $server->getKey());
    }

    public function liveOnServer(ShowcaseContext $context, CompetitionMatch $match, string $serverName): void
    {
        [$session, $server] = $this->sessionAndServer($context, $match, $serverName);

        if ($session === null || $server === null) {
            return;
        }

        $deployment = DB::transaction(function () use ($session, $server): ?Deployment {
            /** @var MatchSession $locked */
            $locked = MatchSession::withoutBrandScope()->lockForUpdate()->findOrFail($session->getKey());

            if ($locked->state !== MatchSessionState::Waiting || $locked->currentDeployment() !== null) {
                return null;
            }

            // AttachManualServer's write, without its ConfigureMatch push
            // (see the class comment): no Action attaches a server without
            // configuring TMT2 on it.
            $deployment = new Deployment;
            $deployment->forceFill([
                'brand_id' => $locked->brand_id,
                'match_session_id' => $locked->getKey(),
                'provider' => DeploymentProvider::Manual,
                'attempt' => $locked->attempt,
                'state' => DeploymentState::Ready,
                'host' => $server->host,
                'port' => $server->port,
                'tv_port' => $server->tv_port,
                'manual_secrets' => [
                    'rcon_password' => $server->secret('rcon_password'),
                    'server_password' => $server->secret('server_password'),
                ],
                'static_server_id' => (string) $server->getKey(),
            ])->save();

            SessionTransitions::move($locked, MatchSessionState::Configuring);
            $locked->save();

            return $deployment;
        });

        if ($deployment === null) {
            $context->note("competition: the live GameOps session of match {$match->getKey()} skipped, the session is no longer waiting");

            return;
        }

        [, $hash] = SessionWebhookToken::issue();

        $context->as('game-ops')->dispatch(
            MarkSessionLive::class,
            $session->refresh(),
            $deployment,
            'showcase-'.$match->getKey(),
            $hash,
            $server->secret('server_password'),
        );
    }

    /**
     * The sessions an ended live edition left open give their servers back
     * (the desk abandons them after the event), so the next edition finds
     * the catalogue free. Runs on every seed, after the foundation concluded
     * the ended editions; a run with nothing ended does nothing.
     */
    public function abandonEndedEditions(ShowcaseContext $context): void
    {
        $ended = Event::query()
            ->where('slug', 'like', ShowcaseStage::LIVE_SLUG_PREFIX.'%')
            ->where('state', EventLifecycleState::Concluded)
            ->pluck('id');

        if ($ended->isEmpty()) {
            return;
        }

        MatchSession::query()
            ->whereIn('event_id', $ended->all())
            ->whereNotIn('state', [MatchSessionState::Ended, MatchSessionState::Cancelled])
            ->orderBy('id')
            ->get()
            ->each(fn (MatchSession $session) => $context->as('game-ops')->dispatch(AbandonSession::class, $session));
    }

    /**
     * The match's session and a catalogue server it may take: the one named,
     * else the first other enabled server nobody holds (an earlier edition
     * may still hold the named one).
     *
     * @return array{0: MatchSession|null, 1: StaticServer|null}
     */
    private function sessionAndServer(ShowcaseContext $context, CompetitionMatch $match, string $serverName): array
    {
        $session = MatchSession::query()->where('competition_match_id', $match->getKey())->first();

        if ($session === null) {
            $context->note("competition: GameOps session of match {$match->getKey()} skipped, the match has no session");

            return [null, null];
        }

        $server = StaticServer::query()
            ->where('is_enabled', true)
            ->orderByRaw('name = ? desc', [$serverName])
            ->orderBy('name')
            ->get()
            ->first(fn (StaticServer $server): bool => StaticServerUsage::busyDeployment((string) $server->getKey(), (string) $session->getKey()) === null);

        if ($server === null) {
            $context->note("competition: GameOps session of match {$match->getKey()} skipped, no catalogue server is free");

            return [null, null];
        }

        return [$session, $server];
    }
}
