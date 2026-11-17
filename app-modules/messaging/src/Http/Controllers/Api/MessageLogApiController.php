<?php

declare(strict_types=1);

namespace Konventix\Messaging\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Konventix\Messaging\Data\MessageLogRowData;
use Konventix\Messaging\Data\MessageMetadataData;
use Konventix\Messaging\Data\MessageResendRowData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Queries\MessageLogQuery;
use Konventix\Messaging\Queries\MessageQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Users\UserDirectory;

/**
 * The delivery log of one brand through the token API (#665): the console's
 * list and detail page (`Admin\MessageLogAdminController`) over the same
 * Queries, so `messaging.view-message-log` is checked by them and the rows are
 * the console scope's; the brand of the path narrows them further, so another
 * brand's message is a 404 whatever its id.
 *
 * Metadata only. The detail page's body, subject and payload sit behind a
 * second capability in the console and have no endpoint here at all
 * ({@see MessageMetadataData}). Both reads answer people's addresses, so the
 * MCP tools carry `personalData` and a call is recorded with the person.
 */
final class MessageLogApiController
{
    #[Endpoint(
        summary: 'List the delivery log of a brand, newest first: recipient, template, channel, status and times, never the mail text',
        errors: ['validation_failed'],
        query: ['limit' => 'int', 'status' => 'string', 'channel' => 'string', 'template' => 'string'],
    )]
    #[Returns(list: true, data: MessageLogRowData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher, UserDirectory $users): JsonResponse
    {
        $brand = $this->brand($request);
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(MessageStatus::class)],
            'channel' => ['nullable', Rule::enum(Channel::class)],
            'template' => ['nullable', 'string', 'max:120'],
        ]);

        $page = $dispatcher->query(MessageLogQuery::class)
            ->where('brand_id', $brand->getKey())
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['channel']), fn ($query) => $query->where('channel', $filters['channel']))
            ->when(isset($filters['template']), fn ($query) => $query->where('template_key', $filters['template']))
            ->orderByDesc('queued_at')
            ->orderByDesc('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        // #788: the recipients' handles, within the brand's own people.
        $handles = $users->namesFor(
            array_values(array_unique(array_filter(collect($page->items())->pluck('recipient_id')->all()))),
            [(string) $brand->getKey()],
        );

        return ListEnvelope::from($page, fn (MessageRecord $record): array => MessageLogRowData::ofModel(
            $record,
            $brand->name,
            $handles[$record->recipient_id ?? '']['username'] ?? null,
        )->toArray());
    }

    #[Endpoint(summary: 'Show one delivery of a brand: its metadata and later resends, never the mail text')]
    #[Returns(data: MessageMetadataData::class)]
    public function show(Request $request, string $message, ActionDispatcher $dispatcher, UserDirectory $users): JsonResponse
    {
        $brand = $this->brand($request);

        /** @var MessageRecord $record */
        $record = $dispatcher->query(MessageQuery::class, $message)->where('brand_id', $brand->getKey())->firstOrFail();

        $resends = MessageResendRowData::listOfModels($dispatcher->query(MessageQuery::class)
            ->where('resent_from_id', $record->getKey())
            ->orderByDesc('queued_at')
            ->limit(50)
            ->get());

        $handle = $record->recipient_id === null
            ? null
            : ($users->namesFor([$record->recipient_id], [(string) $brand->getKey()])[$record->recipient_id]['username'] ?? null);

        return response()->json(['data' => MessageMetadataData::ofModel($record, $brand->name, $resends, $handle)->toArray()]);
    }

    private function brand(Request $request): Brand
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        return $brand;
    }
}
