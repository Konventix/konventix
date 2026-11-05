<?php

declare(strict_types=1);

namespace Konventix\Messaging\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Konventix\Messaging\Data\SuppressionRowData;
use Konventix\Messaging\Models\Suppression;
use Konventix\Messaging\Queries\MessageLogQuery;
use Konventix\Messaging\Queries\SuppressionsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Models\Brand;

/**
 * The Sperrliste of one brand, read only (#665): addresses mail is no longer
 * sent to, with the reason and when (`Admin\SuppressionAdminController::index`
 * over the same Query). The Query's capability is the console's
 * `messaging.manage-suppression-list` (the one that also adds and lifts, D28);
 * lifting has no endpoint, an AI client must not resume mail to a bounced
 * address. The addresses are personal data: the MCP tool is flagged.
 */
final class SuppressionApiController
{
    #[Endpoint(
        summary: 'List the addresses a brand does not send mail to, newest first',
        errors: ['validation_failed'],
        query: ['limit' => 'int', 'state' => 'string'],
    )]
    #[Returns(list: true, data: SuppressionRowData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');
        $state = $request->validate(['state' => ['nullable', Rule::in(['active', 'lifted', 'all'])]])['state'] ?? 'active';

        $canOpenMessages = $dispatcher->canQuery(MessageLogQuery::class);

        $page = $dispatcher->query(SuppressionsQuery::class)
            ->where('messaging_suppressions.brand_id', $brand->getKey())
            ->when($state === 'active', fn ($query) => $query->whereNull('messaging_suppressions.lifted_at'))
            ->when($state === 'lifted', fn ($query) => $query->whereNotNull('messaging_suppressions.lifted_at'))
            ->orderByDesc('messaging_suppressions.suppressed_at')
            ->orderByDesc('messaging_suppressions.id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)))
            ->withQueryString();

        return ListEnvelope::from($page, fn (Suppression $suppression): array => SuppressionRowData::ofModel($suppression, $brand->name, $canOpenMessages)->toArray());
    }
}
