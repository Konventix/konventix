<?php

declare(strict_types=1);

namespace Konventix\Agenda\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Konventix\Agenda\Actions\CancelAgendaItem;
use Konventix\Agenda\Actions\DeleteAgendaItem;
use Konventix\Agenda\Actions\PublishAgendaItem;
use Konventix\Agenda\Actions\SaveAgendaItem;
use Konventix\Agenda\Data\AgendaItemInput;
use Konventix\Agenda\Data\AgendaItemRowData;
use Konventix\Agenda\Enums\ItemState;
use Konventix\Agenda\Http\Controllers\Api\Concerns\ResolvesAgendaEvent;
use Konventix\Agenda\Models\AgendaItem;
use Konventix\Agenda\Queries\AgendaItemsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;

/**
 * The programme items of one event through the token API (#662): the
 * console's item buttons (`Admin\AgendaAdminController`) over the same
 * Actions, which carry `agenda.manage-agenda` and the row rules.
 *
 * An item is created as a draft; only the publish endpoint makes it public and
 * only the cancel endpoint calls it off (the item body has no `state`).
 * Publishing and cancelling announce what the console's do: the contract
 * events (Competition projects a pause flag from them) and the audit entry; no
 * mail goes out today. A published item cannot be deleted, it is cancelled
 * (422 on `item`). A dry run discards all of it with its transaction.
 */
final class ItemApiController
{
    use ResolvesAgendaEvent;

    #[Endpoint(summary: 'List the programme items of an event with their state, in creation order', query: ['state' => 'string'])]
    #[Returns(list: true, data: AgendaItemRowData::class)]
    public function index(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        $filters = $request->validate(['state' => ['nullable', Rule::enum(ItemState::class)]]);

        // Cursor pages need column ordering; the console's start-time order is a raw expression.
        $page = $dispatcher->query(AgendaItemsQuery::class, $summary)
            ->reorder()
            ->orderBy('id')
            ->when($filters['state'] ?? null, static fn ($query, string $state) => $query->where('state', $state))
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, static fn (AgendaItem $item): array => AgendaItemRowData::ofItem($item)->toArray());
    }

    #[Endpoint(summary: 'Create a draft programme item', errors: ['validation_failed'], request: AgendaItemInput::class)]
    #[Returns(data: AgendaItemRowData::class, status: 201)]
    public function store(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        $input = AgendaItemInput::validateAndCreate($request->all());

        /** @var AgendaItem $item */
        $item = $dispatcher->dispatch(SaveAgendaItem::class, $summary->event_id, $summary->brand_id, $input->toData());

        return response()->json(['data' => AgendaItemRowData::ofItem($item)->toArray()], 201);
    }

    #[Endpoint(summary: 'Change a programme item (every field is sent again)', errors: ['validation_failed'], request: AgendaItemInput::class)]
    #[Returns(data: AgendaItemRowData::class)]
    public function update(Request $request, string $event, string $item, ActionDispatcher $dispatcher): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        $model = $this->item($dispatcher, $summary, $item);
        $input = AgendaItemInput::validateAndCreate($request->all());

        /** @var AgendaItem $saved */
        $saved = $dispatcher->dispatch(SaveAgendaItem::class, $summary->event_id, $summary->brand_id, $input->toData(), $model);

        return response()->json(['data' => AgendaItemRowData::ofItem($saved)->toArray()]);
    }

    #[Endpoint(summary: 'Publish a programme item so it is on the public programme')]
    #[Returns(data: AgendaItemRowData::class)]
    public function publish(Request $request, string $event, string $item, ActionDispatcher $dispatcher): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);

        /** @var AgendaItem $published */
        $published = $dispatcher->dispatch(PublishAgendaItem::class, $this->item($dispatcher, $summary, $item));

        return response()->json(['data' => AgendaItemRowData::ofItem($published)->toArray()]);
    }

    #[Endpoint(summary: 'Call a programme item off; it stays on the programme, struck through, with the reason', errors: ['validation_failed'], requestShape: ['reason' => '?string'])]
    #[Returns(data: AgendaItemRowData::class)]
    public function cancel(Request $request, string $event, string $item, ActionDispatcher $dispatcher): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        $model = $this->item($dispatcher, $summary, $item);
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);

        /** @var AgendaItem $cancelled */
        $cancelled = $dispatcher->dispatch(CancelAgendaItem::class, $model, $validated['reason'] ?? null);

        return response()->json(['data' => AgendaItemRowData::ofItem($cancelled)->toArray()]);
    }

    #[Endpoint(summary: 'Delete an item that was never published; a published one is cancelled instead', errors: ['validation_failed'], noContent: true)]
    public function destroy(Request $request, string $event, string $item, ActionDispatcher $dispatcher): Response
    {
        $summary = $this->summary($request, $dispatcher, $event);

        $dispatcher->dispatch(DeleteAgendaItem::class, $this->item($dispatcher, $summary, $item));

        return response()->noContent();
    }
}
