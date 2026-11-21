<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Competition\Actions\CloseLeaderboardStage;
use Konventix\Competition\Actions\DecideStageTie;
use Konventix\Competition\Actions\GenerateBracket;
use Konventix\Competition\Actions\PairNextSwissRound;
use Konventix\Competition\Actions\RegenerateBracket;
use Konventix\Competition\Actions\ResetStage;
use Konventix\Competition\Actions\ScheduleMatch;
use Konventix\Competition\Actions\ScheduleRound;
use Konventix\Competition\Actions\SeedStage;
use Konventix\Competition\Actions\StartMatch;
use Konventix\Competition\Data\ScheduleMatchData;
use Konventix\Competition\Data\ScheduleRoundData;
use Konventix\Competition\Data\SeedOrderData;
use Konventix\Competition\Desk\TournamentDesk;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Http\Controllers\Admin\Concerns\AnswersTheDesk;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Seeding\ManualSeedSource;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Slots\ConsoleSlots;

/**
 * The tournament desk (design §9, D-CMP-20, D-CMP-21): the page, and the
 * half of it that arranges who plays whom and when — seed order, generate,
 * regenerate and reset, closing a leaderboard, the match times and the start.
 * Results live next door in `DeskResultController`.
 *
 * ADR-0015 step 4 (R25, R26): the page opens for any of §9's four desk
 * capabilities (`DeskPowers`, asked before the lookup); every row is read
 * through a view finder and every write is dispatched, each Action carrying
 * `manage-schedule` and the console row rule. Console copy is English.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
class TournamentDeskController
{
    use AnswersTheDesk;
    use ScopesToOperator;

    public function show(Request $request, string $competition, TournamentDesk $desk, ActionDispatcher $dispatcher, ConsoleSlots $slots): Response
    {
        $powers = $this->deskPowers($request);
        abort_unless($powers->opensDesk(), 403);

        $model = $this->competitionRow($dispatcher, $competition);

        // The page carries the game server's join password (#424): keep it
        // out of the browser's readable history after logout.
        Inertia::encryptHistory();

        return Inertia::render('admin/competitions/desk/Desk', [
            'desk' => $desk->for($model, $request->string('stage')->toString() ?: null, $powers, $request->string('match')->toString() ?: null),
            // #819: the check-in desk's panels (Resources' seat locator) for a match's "Show seats". The page binds
            // the match's rosters; it knows nothing of what they show, and a desk account without the hall sees none.
            'slots' => $slots->for('competition.desk.check-in', $model->brand_id, [
                'eventId' => $model->event_id,
                'brandId' => $model->brand_id,
                'competitionId' => (string) $model->getKey(),
            ]),
        ]);
    }

    /**
     * Apply the order the desk dragged (§7.5). Anybody the list leaves out is
     * appended behind it by `ManualSeedSource`.
     */
    public function seed(Request $request, string $stage, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->stageRow($dispatcher, $stage);
        $data = SeedOrderData::validateAndCreate($request->all());

        $this->attempt(fn () => $dispatcher->dispatch(SeedStage::class, $model, new ManualSeedSource(array_values($data->entrantIds))));

        return $this->done(__('Seed order saved.'));
    }

    /** A fresh random order — the default seed source (D-CMP-20). */
    public function shuffle(string $stage, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->stageRow($dispatcher, $stage);

        $this->attempt(fn () => $dispatcher->dispatch(SeedStage::class, $model));

        return $this->done(__('Field shuffled.'));
    }

    public function generate(string $stage, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->stageRow($dispatcher, $stage);

        $this->attempt(fn () => $dispatcher->dispatch(GenerateBracket::class, $model));

        return $this->done(__('Bracket generated.'));
    }

    /** Reset and draw again from the current seed order, in one step (§7.5). */
    public function regenerate(string $stage, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->stageRow($dispatcher, $stage);

        $this->attempt(fn () => $dispatcher->dispatch(RegenerateBracket::class, $model));

        return $this->done(__('Bracket drawn again.'));
    }

    /** The next round of a Swiss stage, drawn from the standings once the last one is played (#792). */
    public function pairNextRound(string $stage, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->stageRow($dispatcher, $stage);

        $this->attempt(fn () => $dispatcher->dispatch(PairNextSwissRound::class, $model));

        return $this->done(__('Next round drawn.'));
    }

    /** Back to undrawn; allowed until the first recorded result (§7.5). */
    public function reset(string $stage, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->stageRow($dispatcher, $stage);

        $this->attempt(fn () => $dispatcher->dispatch(ResetStage::class, $model));

        return $this->done(__('Bracket reset.'));
    }

    /** "Schedule all at" for one round (D-CMP-21). */
    public function scheduleRound(Request $request, string $stage, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->stageRow($dispatcher, $stage);
        $data = ScheduleRoundData::validateAndCreate($request->all());

        $moved = $this->attempt(fn (): int => $dispatcher->dispatch(
            ScheduleRound::class,
            $model,
            $data->bracket,
            $data->round,
            $data->scheduledAtInstant(),
            $this->actorId($request),
        ));

        return $this->done(trans_choice('{0} No matches scheduled.|{1} :count match scheduled.|[2,*] :count matches scheduled.', $moved));
    }

    /** Close a leaderboard stage (board design §9.3). */
    public function close(string $stage, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->stageRow($dispatcher, $stage);

        $this->attempt(fn () => $dispatcher->dispatch(CloseLeaderboardStage::class, $model));

        return $this->done(__('Leaderboard closed.'));
    }

    /** The order of Grand Prix drivers level at the cut, best first (D-CMP-55). */
    public function decideTie(Request $request, string $stage, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->stageRow($dispatcher, $stage);
        $order = $request->validate([
            'order' => ['required', 'array', 'min:2', 'max:64'],
            'order.*' => ['required', 'string', 'ulid'],
        ])['order'];

        $this->attempt(fn () => $dispatcher->dispatch(DecideStageTie::class, $model, array_values($order)));

        return $this->done(__('The order is decided.'));
    }

    /** One match's `scheduled_at` (D-CMP-21). */
    public function scheduleMatch(Request $request, string $match, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->matchRow($dispatcher, $match);
        $data = ScheduleMatchData::validateAndCreate($request->all());

        $this->attempt(fn () => $dispatcher->dispatch(ScheduleMatch::class, $model, $data->scheduledAtInstant(), $this->actorId($request)));

        return $this->done(__('Match scheduled.'));
    }

    /** Start a match (board design §4.4) — idempotent, so a double click is harmless. */
    public function start(Request $request, string $match, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->matchRow($dispatcher, $match);

        /** @var CompetitionMatch $started */
        $started = $this->attempt(fn () => $dispatcher->dispatch(StartMatch::class, $model, $this->actorId($request)));

        // #816: a game-server match without a time is timed now; GameOps starts it once its server is ready.
        if ($started->state === MatchState::Scheduled) {
            return $this->done(__('Match timed for now. The game server is being prepared; the match starts by itself once it is ready.'));
        }

        return $this->done(__('Match started.'));
    }
}
