<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Competition\Actions\ConfirmMatchResult;
use Konventix\Competition\Actions\ConfirmServerResult;
use Konventix\Competition\Actions\DisputeMatchResult;
use Konventix\Competition\Actions\ReportMatchResult;
use Konventix\Competition\Actions\StartMatch;
use Konventix\Competition\Data\DisputeResultData;
use Konventix\Competition\Data\MatchReportData;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Http\Controllers\Concerns\AnswersTheParticipant;
use Konventix\Competition\Http\Controllers\Concerns\ReadsPublicPages;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Pages\MatchSeatsSlot;
use Konventix\Competition\Pages\TournamentPages;
use Konventix\Competition\Queries\MySideQuery;
use Konventix\Competition\Queries\PublicCompetitionsQuery;
use Konventix\Competition\Queries\PublicMatchesQuery;
use Konventix\Competition\Rooms\ChatSlots;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Caching\GuestPageCache;

/**
 * A match's page (design §10) and §8.2/§8.4's participant writes: start,
 * report, confirm, confirm the game server's result, dispute.
 *
 * The page is public; its history and its buttons are for a member of a side
 * (`TournamentPages::matchPage`). The writes are `auth` and throttled
 * (routes file), and the side they speak for is the viewer's own —
 * `MySideQuery`, never taken from the request (ADR-0015 step 4, R27).
 * Somebody on no side gets a 404; the Actions check the same membership
 * again in `authorize()` (R23).
 *
 * A dispute raised here lands where the desk already looks: the match's
 * `disputed_at` and its history, which the desk's open-dispute panel reads
 * (§8.4). There is no participant-side dispute the desk cannot see.
 */
final class MatchPageController
{
    use AnswersTheParticipant;
    use ReadsPublicPages;

    public function show(Request $request, string $slug, string $competition, string $match, TournamentPages $pages, ChatSlots $chat, MatchSeatsSlot $seats, ActionDispatcher $dispatcher): Response
    {
        $reader = $this->reader($request, $dispatcher);
        $event = $this->publicEvent($reader, $slug);
        $owner = $this->publicCompetition($reader, $event, $competition);
        $page = $pages->matchPage($event, $owner, $match, $this->viewerId($request));

        // A live page polls faster than the guest page cache expires.
        if ($page->pollSeconds !== null) {
            GuestPageCache::doNotCache($request);
        }

        /** @var CompetitionMatch $model */
        $model = $reader->query(PublicMatchesQuery::class)->where('competition_id', $owner->id)->whereKey($match)->firstOrFail();

        return Inertia::render('competition/Match', [
            'page' => $page,
            'chat' => $chat->forMatch($model, $request->user()),
            // The way to the seat plan with the match's players ringed (#815), for the sides only.
            'seats' => $seats->forMatch($model, (string) $owner->event_id, $page->viewer->position !== null),
        ]);
    }

    public function start(Request $request, string $competition, string $match, ActionDispatcher $dispatcher): RedirectResponse
    {
        [$model, , $userId] = $this->resolveSide($request, $dispatcher, $competition, $match);

        /** @var CompetitionMatch $started */
        $started = $this->attempt(fn () => $dispatcher->dispatch(StartMatch::class, $model, $userId), 'result');

        // #816: a game-server match without a time is timed now; its server is being prepared.
        if ($started->state === MatchState::Scheduled) {
            return $this->done(__('The game server is being prepared. The match starts by itself once it is ready.'));
        }

        return $this->done(__('Match started. Good luck!'));
    }

    public function report(Request $request, string $competition, string $match, ActionDispatcher $dispatcher): RedirectResponse
    {
        [$model, $side, $userId] = $this->resolveSide($request, $dispatcher, $competition, $match);
        $data = MatchReportData::validateAndCreate($request->all());

        $this->attempt(fn () => $dispatcher->dispatch(ReportMatchResult::class, $model, $side, $data, $userId), 'scores');

        return $this->done(__('Result reported.'));
    }

    public function confirm(Request $request, string $competition, string $match, ActionDispatcher $dispatcher): RedirectResponse
    {
        [$model, $side, $userId] = $this->resolveSide($request, $dispatcher, $competition, $match);

        $this->attempt(fn () => $dispatcher->dispatch(ConfirmMatchResult::class, $model, $side, $userId), 'result');

        return $this->done(__('Result confirmed.'));
    }

    /**
     * The viewer's side agrees with the game server's pending result (spec
     * A8, `sides_confirm`); it is recorded once every side has.
     */
    public function confirmServer(Request $request, string $competition, string $match, ActionDispatcher $dispatcher): RedirectResponse
    {
        [$model, $side, $userId] = $this->resolveSide($request, $dispatcher, $competition, $match);

        $this->attempt(fn () => $dispatcher->dispatch(ConfirmServerResult::class, $model, $side, $userId), 'result');

        return $this->done(__('Game server result confirmed.'));
    }

    public function dispute(Request $request, string $competition, string $match, ActionDispatcher $dispatcher): RedirectResponse
    {
        [$model, $side, $userId] = $this->resolveSide($request, $dispatcher, $competition, $match);
        $data = DisputeResultData::validateAndCreate($request->all());

        $this->attempt(fn () => $dispatcher->dispatch(DisputeMatchResult::class, $model, $side, $data->reason, $userId), 'reason');

        return $this->done(__('Result disputed. The organizers decide.'));
    }

    /**
     * The match (of a publicly visible competition of this brand) and the
     * viewer's side of it — a 404 for anything else.
     *
     * @return array{0: CompetitionMatch, 1: Entrant, 2: string}
     */
    private function resolveSide(Request $request, ActionDispatcher $dispatcher, string $competition, string $match): array
    {
        $owner = $dispatcher->query(PublicCompetitionsQuery::class)->whereKey($competition)->firstOrFail();

        /** @var CompetitionMatch $model */
        $model = $dispatcher->query(PublicMatchesQuery::class)
            ->where('competition_id', $owner->id)
            ->whereKey($match)
            ->firstOrFail();

        $userId = $this->actorId($request);

        /** @var Entrant $side */
        $side = $dispatcher->query(MySideQuery::class, $model)->firstOrFail();

        return [$model, $side, $userId];
    }
}
