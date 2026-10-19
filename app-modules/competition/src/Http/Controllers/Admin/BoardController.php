<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Competition\Board\BoardCache;
use Konventix\Competition\Board\People\StagePeople;
use Konventix\Competition\Data\BoardPageData;
use Konventix\Competition\Data\BoardPlayCallData;
use Konventix\Competition\Data\BoardPowersData;
use Konventix\Competition\Data\BoardStageData;
use Konventix\Competition\Desk\TournamentDesk;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\PlayCall;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The competition board (board design §7, D-CMP-30): the page, its JSON
 * refetch and the block modal's lazy tabs. `ViewCompetitions` opens all
 * three; writes live in `BoardPlanController`, `BoardPauseController` and
 * the desk's controllers. An event of another operator's brand, or of a
 * brand with `competition` off, answers 404 (`ScopesToOperator`). Console
 * copy is English.
 */
#[ConsoleSelectionClass(SelectionClass::EventBound)]
final class BoardController
{
    use ScopesToOperator;

    public function show(Request $request, ConsoleSelection $selection, ConsoleEventSources $sources, BoardCache $cache): Response
    {
        Gate::authorize(Permission::ViewCompetitions->value);

        $events = $this->operatorEvents($sources);
        $requested = $request->string('event')->toString();
        $event = $this->chosenEvent($requested !== '' ? $requested : $selection->eventId(), $events);

        abort_if($requested !== '' && $event === null, 404);

        $box = BoardCache::box($request->query('box'));

        return Inertia::render('admin/competitions/board/Board', [
            'page' => new BoardPageData(
                board: $event === null ? null : $cache->remember($event['brandId'], $event['id'], $box),
                events: array_map(static fn (array $each): array => ['id' => $each['id'], 'name' => $each['name']], $events),
                selectedEventId: $event['id'] ?? null,
                boxMinutes: $box,
                powers: BoardPowersData::current(),
            ),
        ]);
    }

    public function data(Request $request, ConsoleEventSources $sources, BoardCache $cache): JsonResponse
    {
        Gate::authorize(Permission::ViewCompetitions->value);

        $event = $this->chosenEvent($request->string('event')->toString(), $this->operatorEvents($sources));

        abort_if($event === null, 404);

        return response()->json($cache->remember($event['brandId'], $event['id'], BoardCache::box($request->query('box')))->toArray());
    }

    public function stage(Request $request, string $stage, TournamentDesk $desk, StagePeople $people): JsonResponse
    {
        Gate::authorize(Permission::ViewCompetitions->value);

        /** @var Stage $model */
        $model = Stage::withoutBrandScope()->findOrFail($stage);
        $this->ensureOperatorOwns($model->brand_id);

        /** @var Competition $competition */
        $competition = Competition::withoutBrandScope()->where('brand_id', $model->brand_id)->findOrFail($model->competition_id);

        return response()->json((new BoardStageData(
            desk: $desk->for($competition, $model->id, $this->deskPowers($request)),
            people: $people->for($model),
            calls: array_values(PlayCall::withoutBrandScope()
                ->where('brand_id', $model->brand_id)
                ->where('stage_id', $model->id)
                ->orderByDesc('issued_at')
                ->get()
                ->unique(fn (PlayCall $call): string => $call->roundKey() ?? '')
                ->map(fn (PlayCall $call): BoardPlayCallData => BoardPlayCallData::ofCall($call))
                ->all()),
        ))->toArray());
    }

    /**
     * @param  list<array{id: string, name: string, brandId: string}>  $events
     * @return array{id: string, name: string, brandId: string}|null
     */
    private function chosenEvent(?string $eventId, array $events): ?array
    {
        if ($eventId === null || $eventId === '') {
            return null;
        }

        foreach ($events as $event) {
            if ($event['id'] === $eventId) {
                return $event;
            }
        }

        return null;
    }
}
