<?php

declare(strict_types=1);

namespace Konventix\GameOps\Sessions;

use Closure;
use Illuminate\Validation\ValidationException;
use Konventix\GameOps\Actions\AbandonSession;
use Konventix\GameOps\Actions\AcquireServer;
use Konventix\GameOps\Actions\AttachManualServer;
use Konventix\GameOps\Actions\ConfigureAnyway;
use Konventix\GameOps\Actions\ReleaseServer;
use Konventix\GameOps\Actions\RetrySession;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * What the desk may do with a session, asked the same way by the console
 * (`Admin\SessionAdminController`) and the token API (`Api\SessionApiController`,
 * #751): the state's affordances (`DeskAffordances`) together with the caller's
 * capability, the "moved on meanwhile" rule, and the live-session confirmation.
 * The Actions stay the authority on every transition; this is the shared
 * front door, so the two surfaces cannot drift apart.
 */
final class DeskActions
{
    /**
     * Which of the six buttons are on offer to the dispatcher's actor right
     * now: the state allows it and the actor holds the capability for this row.
     *
     * @return array{start: bool, retry: bool, manualServer: bool, configureAnyway: bool, release: bool, abandon: bool}
     */
    public static function available(ActionDispatcher $dispatcher, MatchSession $session, ?Deployment $current): array
    {
        $states = DeskAffordances::for($session, $current);

        return [
            'start' => $states['start'] && $dispatcher->can(AcquireServer::class, $session),
            'retry' => $states['retry'] && $dispatcher->can(RetrySession::class, $session),
            'manualServer' => $states['manualServer'] && $dispatcher->can(AttachManualServer::class, $session),
            'configureAnyway' => $states['configureAnyway'] && $dispatcher->can(ConfigureAnyway::class, $session),
            'release' => $states['release'] && $dispatcher->can(ReleaseServer::class, $session),
            'abandon' => $states['abandon'] && $dispatcher->can(AbandonSession::class, $session),
        ];
    }

    /**
     * Runs one button if the session's state still allows it. False when the
     * session has moved on, either seen up front or by the Action's own
     * transition guard: two people pressing at once is normal on event day,
     * and neither surface turns it into a 500.
     *
     * @param  'start'|'retry'|'manualServer'|'configureAnyway'|'release'|'abandon'  $affordance
     * @param  Closure(MatchSession): mixed  $run
     */
    public static function run(MatchSession $session, string $affordance, Closure $run): bool
    {
        if (! DeskAffordances::for($session, $session->currentDeployment())[$affordance]) {
            return false;
        }

        try {
            $run($session);
        } catch (IllegalSessionTransition) {
            return false;
        }

        return true;
    }

    /**
     * After a match went live its server is given back only on a desk
     * confirmation (the reclaim rule, spec §4.5).
     */
    public static function requireConfirmationWhileLive(MatchSession $session, bool $confirmed): void
    {
        if ($session->state === MatchSessionState::Live && ! $confirmed) {
            throw ValidationException::withMessages([
                'confirmed' => __('The match is live. Confirm that its server may go.'),
            ]);
        }
    }
}
