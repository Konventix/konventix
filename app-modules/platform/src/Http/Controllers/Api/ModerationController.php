<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Konventix\Platform\Actions\Interactions\ApproveComment;
use Konventix\Platform\Actions\Interactions\HideComment;
use Konventix\Platform\Actions\Interactions\RemoveComment;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\Api\PlatformModerationDecisionData;
use Konventix\Platform\Data\Api\PlatformModerationRowData;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Interactions\InteractionRefused;
use Konventix\Platform\Interactions\ModerationQueue;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Queries\ModerationCommentsQuery;

/**
 * The moderation queue and the three comment decisions through the token API
 * (#741), API-only, over the console's `ModerationCommentsQuery`, `ModerationQueue`
 * and `ApproveComment` / `HideComment` / `RemoveComment` (`platform.moderate-interactions`).
 * A token has no user id: the Actions take the moderator as optional and the
 * audit entry names the token. Closing a report (`ResolveReport`) is not here: it
 * can remove another module's subject, and those modules record a person as
 * moderator.
 */
final class ModerationController
{
    #[Endpoint(summary: 'List the moderation queue of a brand: pending comments (oldest first) or reported targets (most reported first)', errors: ['validation_failed'], query: ['kind' => 'string'])]
    #[Returns(data: PlatformModerationRowData::class, list: true)]
    public function index(Request $request, ActionDispatcher $dispatcher, ModerationQueue $queue): JsonResponse
    {
        $dispatcher->query(ModerationCommentsQuery::class);
        $filters = $request->validate(['kind' => ['nullable', 'in:reports,pending']]);
        $brandId = (string) $request->attributes->get('brand')->getKey();
        $perPage = max(1, min((int) $request->query('limit', 50), 100));

        if (($filters['kind'] ?? 'reports') === 'pending') {
            $page = $queue->pending([$brandId], null, null, $perPage);
            $rows = array_map(fn (InteractionComment $comment): array => (new PlatformModerationRowData(
                'pending', $comment->brand_id, $comment->module, $comment->subject_type, $comment->id, $comment->id, $comment->state->value,
                Str::limit($comment->body, 280), [], (int) $comment->report_count, (string) $comment->created_at?->toIso8601String(),
            ))->toArray(), $page->items());
        } else {
            $page = $queue->reports([$brandId], null, null, $perPage);
            $rows = array_map(fn (object $target): array => (new PlatformModerationRowData(
                'report', $target->brand_id, $target->module, $target->subject_type, $target->subject_id,
                ModerationQueue::isCommentTarget($target->module, $target->subject_type) ? $target->subject_id : null, null, null,
                array_values(array_filter(explode(',', $target->reasons))), (int) $target->report_count, Carbon::parse($target->first_reported_at)->toIso8601String(),
            ))->toArray(), $page->items());
        }

        return response()->json(['data' => $rows, 'meta' => ['count' => count($rows)], 'links' => ['next' => $page->hasMorePages() ? $page->nextPageUrl() : null]]);
    }

    #[Endpoint(summary: 'Approve a pending or hidden comment so it shows', errors: ['not_found', 'http_409'])]
    #[Returns(data: PlatformModerationDecisionData::class)]
    public function approve(Request $request, string $comment, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->decide($request, $comment, $dispatcher, ApproveComment::class);
    }

    #[Endpoint(summary: 'Hide a comment from visitors; it can be approved again', errors: ['not_found', 'http_409'])]
    #[Returns(data: PlatformModerationDecisionData::class)]
    public function hide(Request $request, string $comment, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->decide($request, $comment, $dispatcher, HideComment::class);
    }

    #[Endpoint(summary: 'Remove a comment for good', errors: ['not_found', 'http_409'])]
    #[Returns(data: PlatformModerationDecisionData::class)]
    public function remove(Request $request, string $comment, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->decide($request, $comment, $dispatcher, RemoveComment::class);
    }

    /** @param  class-string  $action */
    private function decide(Request $request, string $comment, ActionDispatcher $dispatcher, string $action): JsonResponse
    {
        $brandId = (string) $request->attributes->get('brand')->getKey();
        $model = $dispatcher->query(ModerationCommentsQuery::class)->where('brand_id', $brandId)->whereKey($comment)->firstOrFail();

        try {
            $model = $dispatcher->dispatch($action, $model, null);
        } catch (InteractionRefused $refused) {
            abort(409, $refused->getMessage());
        }

        return response()->json(['data' => (new PlatformModerationDecisionData($model->id, $model->state->value))->toArray()]);
    }
}
