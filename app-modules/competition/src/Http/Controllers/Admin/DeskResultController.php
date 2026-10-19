<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Konventix\Competition\Actions\ConfirmServerResultAtDesk;
use Konventix\Competition\Actions\CorrectMatchResult;
use Konventix\Competition\Actions\RecordResultAtDesk;
use Konventix\Competition\Actions\RejectScoreEntry;
use Konventix\Competition\Actions\RejectServerResult;
use Konventix\Competition\Actions\ResolveDispute;
use Konventix\Competition\Actions\SubmitScoreEntry;
use Konventix\Competition\Actions\VerifyScoreEntry;
use Konventix\Competition\Data\DeskScoreLineData;
use Konventix\Competition\Data\ScoreEntryData;
use Konventix\Competition\Http\Controllers\Admin\Concerns\AnswersTheDesk;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Queries\EntrantsAdminQuery;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * The tournament desk's results (design §8, §9): the per-match record,
 * correct and resolve dialogs, the game server's result, and a leaderboard's
 * verification queue.
 *
 * ADR-0015 step 4 (R24, R26): every row is read through a view finder, every
 * write is dispatched. Recording, working the queue and the server result
 * are `RecordResults`; correcting is `CorrectResults`; resolving a dispute
 * is whichever the match's state names (`ResolveDispute::authorize()`,
 * §8.4). No endpoint here takes an upload. Console copy is English.
 */
class DeskResultController
{
    use AnswersTheDesk;
    use ScopesToOperator;

    /** The desk records a head-to-head result itself (§8.1, §8.2 step 3). */
    public function record(Request $request, string $match, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->matchRow($dispatcher, $match);
        $data = DeskScoreLineData::validateAndCreate($request->all());

        $this->attempt(fn () => $dispatcher->dispatch(
            RecordResultAtDesk::class,
            $model,
            $data->scoresByPosition(),
            $data->winnerEntrantId,
            $this->actorId($request),
        ));

        return $this->done(__('Result recorded.'));
    }

    /**
     * Rewrite a finished match's result (§8.5). The note is mandatory the
     * moment the correction voids a downstream result, and
     * `CorrectMatchResult` says so as a field error on `note`.
     */
    public function correct(Request $request, string $match, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->matchRow($dispatcher, $match);
        $data = DeskScoreLineData::validateAndCreate($request->all());

        $this->attempt(fn () => $dispatcher->dispatch(
            CorrectMatchResult::class,
            $model,
            $data->scoresByEntrant(),
            $data->winnerEntrantId,
            $this->actorId($request),
            $data->note,
        ));

        return $this->done(__('Result corrected.'));
    }

    /** Decide a disputed match with the note both sides are shown (§8.4). */
    public function resolve(Request $request, string $match, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->matchRow($dispatcher, $match);
        $data = DeskScoreLineData::validateAndCreate($request->all());

        $this->attempt(fn () => $dispatcher->dispatch(
            ResolveDispute::class,
            $model,
            $data->scoresByPosition(),
            $data->winnerEntrantId,
            $this->actorId($request),
            (string) $data->note,
        ));

        return $this->done(__('Dispute resolved.'));
    }

    /** Take the game server's result over (spec A8); `reportId` is the result the desk saw. */
    public function confirmServerResult(Request $request, string $match, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->matchRow($dispatcher, $match);
        $reportId = $request->validate(['reportId' => ['required', 'string']])['reportId'];

        $this->attempt(fn () => $dispatcher->dispatch(ConfirmServerResultAtDesk::class, $model, $this->actorId($request), $reportId));

        return $this->done(__('Game server result recorded.'));
    }

    /**
     * Turn the game server's result down (spec A8). The note is optional; the
     * desk page sends none, an API caller may.
     */
    public function rejectServerResult(Request $request, string $match, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->matchRow($dispatcher, $match);
        $data = $request->validate(['reportId' => ['required', 'string'], 'note' => ['nullable', 'string', 'max:500']]);
        $note = $data['note'] ?? null;

        $this->attempt(fn () => $dispatcher->dispatch(RejectServerResult::class, $model, $this->actorId($request), $data['reportId'], is_string($note) ? $note : null));

        return $this->done(__('Game server result rejected.'));
    }

    /** A score the desk enters itself is verified on creation (§8.3). */
    public function enterScore(Request $request, string $stage, ActionDispatcher $dispatcher): RedirectResponse
    {
        $stageModel = $this->stageRow($dispatcher, $stage);

        $entrantId = $request->validate(['entrantId' => ['required', 'ulid']])['entrantId'];
        $data = ScoreEntryData::validateAndCreate([...$request->all(), 'proofMediaId' => null]);

        /** @var Entrant $entrant */
        $entrant = $dispatcher->query(EntrantsAdminQuery::class, [$stageModel->brand_id])
            ->where('competition_id', $stageModel->competition_id)
            ->findOrFail($entrantId);

        $this->attempt(fn () => $dispatcher->dispatch(SubmitScoreEntry::class, $stageModel, $entrant, $data, $this->actorId($request), true));

        return $this->done(__('Score entered.'));
    }

    public function verify(Request $request, string $entry, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->scoreEntryRow($dispatcher, $entry);

        $this->attempt(fn () => $dispatcher->dispatch(VerifyScoreEntry::class, $model, $this->actorId($request)));

        return $this->done(__('Score verified.'));
    }

    public function reject(Request $request, string $entry, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->scoreEntryRow($dispatcher, $entry);
        $note = $request->validate(['rejectionNote' => ['required', 'string', 'max:255']])['rejectionNote'];

        $this->attempt(fn () => $dispatcher->dispatch(RejectScoreEntry::class, $model, $this->actorId($request), $note));

        return $this->done(__('Score rejected; the participant sees why.'));
    }
}
