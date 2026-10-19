<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Actions\SubmitScoreEntry;
use Konventix\Competition\Data\EnterCompetitionData;
use Konventix\Competition\Data\ScoreEntryData;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Http\Controllers\Concerns\AnswersTheParticipant;
use Konventix\Competition\Http\Controllers\Concerns\ReadsPublicPages;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Pages\TournamentPages;
use Konventix\Competition\Queries\MyEntrantsQuery;
use Konventix\Competition\Queries\MyTeamsQuery;
use Konventix\Competition\Queries\PublicCompetitionsQuery;
use Konventix\Competition\Rooms\ChatSlots;
use Konventix\Competition\Support\EntryEligibility;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Caching\GuestPageCache;

/**
 * A competition's public page (design §10) and the two participant writes
 * that hang off it: a captain entering a team (§5.2), and a leaderboard
 * score (§8.3).
 *
 * The page is public and brand-scoped (`TournamentPages`). The writes are
 * `auth` and throttled (routes file); who may make them is membership, never
 * a capability (§11), and the entrant is always the viewer's own — derived
 * from their roster, never taken from the request, so nobody can enter or
 * score for a team they are not on.
 */
final class CompetitionPageController
{
    use AnswersTheParticipant;
    use ReadsPublicPages;

    public function show(Request $request, string $slug, string $competition, TournamentPages $pages, ChatSlots $chat, ActionDispatcher $dispatcher): Response
    {
        $reader = $this->reader($request, $dispatcher);
        $event = $this->publicEvent($reader, $slug);
        $model = $this->publicCompetition($reader, $event, $competition);
        $page = $pages->competitionPageProps($event, $model, $this->viewerId($request));

        // A running competition's page polls every POLL_SECONDS, faster than
        // the guest page cache expires: a guest would reload stale brackets.
        if ($page['pollSeconds'] !== null) {
            GuestPageCache::doNotCache($request);
        }

        return Inertia::render('competition/Competition', [
            'page' => $page,
            'chat' => $chat->forCompetition($model, $request->user()),
        ]);
    }

    /**
     * The captain enters one of their teams (§5.2). A team they do not
     * captain is a 404 (`MyTeamsQuery`, captains only): a 403 would say the
     * ULID names a team.
     */
    public function enter(Request $request, string $competition, ActionDispatcher $dispatcher, EntryEligibility $eligibility): RedirectResponse
    {
        $model = $this->find($dispatcher, $competition);
        $data = EnterCompetitionData::validateAndCreate($request->all());
        $userId = $this->actorId($request);

        $team = $dispatcher->query(MyTeamsQuery::class, true)->whereKey($data->teamId)->first();
        abort_if($team === null, 404);

        // §5.1: everyone who enters holds a confirmed registration for the
        // event, or since #330 a ticket in their own name (§5.1 addendum).
        // The roster is handed to the Action as the entering members, which
        // is what makes `EnterCompetition` check each of them. Asked here
        // first only to answer in German with one sentence rather than the
        // Action's English cause.
        $roster = $team->memberUserIds();

        if (! $eligibility->everyoneMayEnter($model, $roster)) {
            throw ValidationException::withMessages([
                'teamId' => __('Everyone on the team needs a confirmed registration for the event or a ticket in their name before you can sign up.'),
            ]);
        }

        // §5.6's linked-account rule is the Action's alone, so a closed
        // signup or a double entry is refused first, as it should be.
        // `attempt()` answers it in German and says "du" to the captain.
        $this->attempt(fn () => $dispatcher->dispatch(EnterCompetition::class, $model, $team, $roster), 'teamId', $userId);

        return $this->done(__('Your team is signed up.'));
    }

    /**
     * A score for the viewer's own entrant on a leaderboard (§8.3): an
     * active entrant of this competition whose team they are on
     * (`MyEntrantsQuery`), or 404. It counts once the desk has verified it.
     */
    public function submitScore(Request $request, string $competition, TournamentPages $pages, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->find($dispatcher, $competition);
        $userId = $this->actorId($request);

        $entrant = $dispatcher->query(MyEntrantsQuery::class)
            ->where('competition_id', $model->id)
            ->whereIn('state', [EntrantState::Registered->value, EntrantState::CheckedIn->value])
            ->first();
        $stage = $pages->stageOf($model);
        abort_if($entrant === null || $stage === null, 404);

        $data = ScoreEntryData::validateAndCreate($request->all());

        $this->attempt(fn () => $dispatcher->dispatch(SubmitScoreEntry::class, $stage, $entrant, $data, $userId), 'value');

        return $this->done(__('Result submitted. It counts once the organizers have confirmed it.'));
    }

    /**
     * A competition the public may see under the brand of the request
     * (`PublicCompetitionsQuery`); anything else is a 404 (§4).
     */
    private function find(ActionDispatcher $dispatcher, string $competition): Competition
    {
        /** @var Competition */
        return $dispatcher->query(PublicCompetitionsQuery::class)->whereKey($competition)->firstOrFail();
    }
}
