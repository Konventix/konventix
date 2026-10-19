<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Competition\Actions\CheckInEntrant;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\LeaveTeam;
use Konventix\Competition\Actions\RegenerateInviteCode;
use Konventix\Competition\Actions\WithdrawEntrant;
use Konventix\Competition\Enums\WithdrawalReason;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Pages\MyTournamentsPage;
use Konventix\Competition\Queries\MyEntrantsQuery;
use Konventix\Competition\Queries\MyTeamsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandContext;

/**
 * "Meine Turniere" (design §10): the person's teams and entries, the invite
 * code their captaincy entitles them to see, and the things they may do
 * about it — leave a team, regenerate the code, withdraw the entry, check
 * the team in.
 *
 * **Authorization is membership** (ADR-0015 step 4, R23, R24). The rows come
 * from `MyTeamsQuery` and `MyEntrantsQuery`, so anything that is not yours is
 * a 404 — a 403 on a ULID confirms the ULID names something (R4). What a
 * member who is not captain may not do (regenerate, withdraw) is the
 * Action's `authorize()`, which answers 403 exactly where this controller's
 * `abort_unless` used to.
 *
 * Names come from `ParticipantProfile` (§10), this module's own read model;
 * Identity's `User` is never imported. Copy is German (ADR-0001).
 */
final class MyTournamentsController
{
    public function index(Request $request, ActionDispatcher $dispatcher, MyTournamentsPage $page): Response
    {
        $teams = $dispatcher->query(MyTeamsQuery::class)->orderBy('name')->get();

        return Inertia::render('competition/my/Tournaments', $page->props($this->actorId($request), $this->brandId(), $teams));
    }

    public function storeTeam(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $validated = $request->validate([
            'eventId' => ['required', 'ulid'],
            'name' => ['required', 'string', 'max:80'],
        ]);

        try {
            $dispatcher->dispatch(CreateTeam::class, $this->brandId(), $validated['eventId'], $validated['name'], $this->actorId($request));
        } catch (CompetitionEntryException $e) {
            return back()->withErrors(['name' => $e->participantMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Team created.')]);

        return back();
    }

    public function leave(Request $request, string $team, ActionDispatcher $dispatcher): RedirectResponse
    {
        $userId = $this->actorId($request);

        $dispatcher->dispatch(LeaveTeam::class, $this->findOwnTeam($dispatcher, $team), $userId);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('You left the team.')]);

        return back();
    }

    /**
     * Only the captain, per §5.2 — `RegenerateInviteCode` refuses a member
     * (403). A member regenerating the code would be locking their own team
     * out of Discord.
     */
    public function regenerateCode(Request $request, string $team, ActionDispatcher $dispatcher, RegenerateInviteCode $regenerate): RedirectResponse
    {
        $userId = $this->actorId($request);
        $model = $this->findOwnTeam($dispatcher, $team);

        // Part 2b dispatches this Action (R24) and drops the captaincy check.
        abort_unless($model->isCaptain($userId), 403);

        $regenerate->handle($model);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('New invite code generated.')]);

        return back();
    }

    /**
     * The captain pulls the team out of one competition (§5.5). Until
     * `Running` only — the Action refuses later, and the refusal comes back
     * as a message rather than a 500. A member is refused by the Action (403).
     */
    public function withdraw(Request $request, string $entrant, ActionDispatcher $dispatcher, WithdrawEntrant $withdraw): RedirectResponse
    {
        $userId = $this->actorId($request);
        $model = $this->findOwnEntrant($dispatcher, $entrant);

        // Part 2b dispatches this Action (R24) and drops the captaincy check.
        $team = $dispatcher->query(MyTeamsQuery::class)->whereKey($model->competition_team_id)->firstOrFail();
        abort_unless($team->isCaptain($userId), 403);

        try {
            $withdraw->handle($model, WithdrawalReason::CaptainWithdrew);
        } catch (CompetitionEntryException $e) {
            return back()->withErrors(['entrant' => $e->participantMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Entry withdrawn.')]);

        return back();
    }

    /**
     * The captain checks the team in themselves (design §6), during the
     * window of `check_in_opens_minutes_before` minutes before `starts_at`.
     * The mode, the window and the captaincy are the Action's, so the page
     * and the endpoint cannot drift apart. There is no self-service undo.
     */
    public function checkIn(Request $request, string $entrant, ActionDispatcher $dispatcher, CheckInEntrant $checkIn): RedirectResponse
    {
        $userId = $this->actorId($request);

        try {
            // Part 2b dispatches this Action (R24).
            $checkIn->handle($this->findOwnEntrant($dispatcher, $entrant), $userId);
        } catch (CompetitionEntryException $e) {
            return back()->withErrors(['entrant' => $e->participantMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Your team is checked in.')]);

        return back();
    }

    /** An entry of a team the viewer is on, at a public event, or 404. */
    private function findOwnEntrant(ActionDispatcher $dispatcher, string $entrant): Entrant
    {
        /** @var Entrant */
        return $dispatcher->query(MyEntrantsQuery::class)->whereKey($entrant)->firstOrFail();
    }

    /** A team the viewer is on, or 404 — never 403. */
    private function findOwnTeam(ActionDispatcher $dispatcher, string $team): CompetitionTeam
    {
        /** @var CompetitionTeam */
        return $dispatcher->query(MyTeamsQuery::class)->whereKey($team)->firstOrFail();
    }

    private function actorId(Request $request): string
    {
        $user = $request->user();
        abort_if($user === null, 403);

        return (string) $user->getAuthIdentifier();
    }

    private function brandId(): string
    {
        return (string) app(BrandContext::class)->currentOrFail()->getKey();
    }
}
