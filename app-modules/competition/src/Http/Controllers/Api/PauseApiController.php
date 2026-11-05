<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Competition\Actions\CreatePause;
use Konventix\Competition\Actions\DeletePause;
use Konventix\Competition\Actions\UpdatePause;
use Konventix\Competition\Data\NewPauseData;
use Konventix\Competition\Data\PauseApiData;
use Konventix\Competition\Data\PauseData;
use Konventix\Competition\Http\Controllers\Api\Concerns\ResolvesPlanningRows;
use Konventix\Competition\Models\CompetitionPause;
use Konventix\Competition\Queries\PausesAdminQuery;
use Konventix\Competition\Support\BrandEvents;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;

/**
 * The board's pauses through the token API (#666): the console's pause editor
 * (`Admin\BoardPauseController`) over the same Actions and finder Query. A
 * write takes `competition.manage-schedule`, the list `view-competitions`.
 *
 * A pause belongs to an event, not to a competition: it stops or slows every
 * running tournament of that event on the board. Hand-made pauses are the
 * only ones that change here; a pause Agenda projected from a programme item
 * flagged "pauses tournaments" is listed with `fromAgenda: true` and refused
 * on update and delete with a 409, exactly as the console refuses it, as is
 * any write once the event is over. Changing a pause re-announces the
 * projected end of the event's competitions, which is how it can move the end
 * Agenda shows on the public programme.
 */
final class PauseApiController
{
    use ResolvesPlanningRows;

    #[Endpoint(summary: 'List the brand\'s board pauses, by start, optionally of one event', query: ['event' => 'string'])]
    #[Returns(list: true, data: PauseApiData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brandId = (string) $this->brand($request)->getKey();
        $filters = $request->validate(['event' => ['nullable', 'ulid']]);

        $page = $dispatcher->query(PausesAdminQuery::class, [$brandId])
            ->when(isset($filters['event']), fn ($query) => $query->where('event_id', $filters['event']))
            ->orderBy('starts_at')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (CompetitionPause $pause): array => PauseApiData::ofPause($pause)->toArray());
    }

    #[Endpoint(summary: 'Enter a pause on the board for an event', errors: ['validation_failed', 'http_409'], request: NewPauseData::class)]
    #[Returns(data: PauseApiData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher, BrandEvents $events): JsonResponse
    {
        $brandId = (string) $this->brand($request)->getKey();
        $new = NewPauseData::validateAndCreate($request->all());
        $eventId = $new->eventId;
        $events->ensureKnown($brandId, $eventId);
        $data = $new->pause();

        /** @var CompetitionPause $pause */
        $pause = $this->refusing(fn () => $dispatcher->dispatch(CreatePause::class, $brandId, $eventId, $data));

        return response()->json(['data' => PauseApiData::ofPause($pause->refresh())->toArray()], 201);
    }

    #[Endpoint(summary: 'Replace a hand-made pause', errors: ['validation_failed', 'http_409'], request: PauseData::class)]
    #[Returns(data: PauseApiData::class)]
    public function update(Request $request, string $pause, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->pause($request, $dispatcher, $pause);
        $data = PauseData::validateAndCreate($request->all());

        /** @var CompetitionPause $model */
        $model = $this->refusing(fn () => $dispatcher->dispatch(UpdatePause::class, $model, $data));

        return response()->json(['data' => PauseApiData::ofPause($model->refresh())->toArray()]);
    }

    #[Endpoint(summary: 'Delete a hand-made pause', errors: ['http_409'], noContent: true)]
    public function destroy(Request $request, string $pause, ActionDispatcher $dispatcher): Response
    {
        $model = $this->pause($request, $dispatcher, $pause);

        $this->refusing(fn () => $dispatcher->dispatch(DeletePause::class, $model));

        return response()->noContent();
    }
}
