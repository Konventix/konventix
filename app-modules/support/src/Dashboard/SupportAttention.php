<?php

declare(strict_types=1);

namespace Konventix\Support\Dashboard;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Dashboard\AttentionItem;
use Konventix\Platform\Dashboard\AttentionProvider;
use Konventix\Platform\Dashboard\DashboardSelection;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Queries\SupportRequestsQuery;

/**
 * Support's lines in the console dashboard's "needs attention" list (#504,
 * addendum §7): the requests nobody has looked at yet (`received`), with the
 * age of the oldest, and every open request (received, seen, in progress).
 *
 * Read through `SupportRequestsQuery`, so the person sees exactly the
 * requests their queue shows them (`ChecksSupportScope`). One brand picked:
 * that brand's requests, as the queue's brand filter defaults from the pick.
 * "All brands": everything the Query returns, the console-filed requests
 * (no brand) included. The links open the queue — the unseen line filtered
 * to `received`, oldest first (`dir` is the list's sort-direction
 * parameter, `HasDataTableQuery::resolveSort()`).
 *
 * Registered at boot into a singleton: everything request-bound is resolved
 * inside `items()`.
 */
final class SupportAttention implements AttentionProvider
{
    /** An unseen request older than this turns the line into a warning. */
    public const int WARN_AFTER_HOURS = 24;

    public function module(): string
    {
        return 'support';
    }

    public function query(): string
    {
        return SupportRequestsQuery::class;
    }

    public function items(Actor $actor, array $brandIds): array
    {
        // The queue's own brand filter, so the tile and the queue agree: one
        // picked brand goes to the Query as its `brand` filter (which also
        // keeps a brand user's own console reports); all brands, or a reach
        // of several brands with none picked, adds nothing to the Query's
        // own visibility.
        $picked = ! app(DashboardSelection::class)->isAllBrands() && count($brandIds) === 1
            ? (string) $brandIds[0]
            : null;

        /** @var Builder<SupportRequest> $requests */
        $requests = app(ActionDispatcher::class)->as($actor)->query(
            SupportRequestsQuery::class,
            $picked === null ? [] : ['brand' => $picked],
        );

        $open = (clone $requests)->open()->count();

        $unseen = (clone $requests)->where('state', SupportRequestState::Received);
        $unseenCount = (clone $unseen)->count();
        $oldest = $unseenCount === 0 ? null : (clone $unseen)->min('created_at');
        $oldestAt = $oldest === null ? null : CarbonImmutable::parse((string) $oldest, 'UTC');

        $overdue = $oldestAt !== null && $oldestAt->lessThan(CarbonImmutable::now()->subHours(self::WARN_AFTER_HOURS));

        return [
            new AttentionItem(
                key: 'support.unseen',
                label: __('Unseen support requests'),
                count: $unseenCount,
                oldestAt: $oldestAt,
                url: route('admin.support.requests.index', [
                    'state' => SupportRequestState::Received->value,
                    'sort' => 'created_at',
                    'dir' => 'asc',
                ], absolute: false),
                severity: $overdue ? AttentionItem::SEVERITY_WARNING : AttentionItem::SEVERITY_INFO,
            ),
            new AttentionItem(
                key: 'support.open',
                label: __('Open support requests'),
                count: $open,
                oldestAt: null,
                url: route('admin.support.requests.index', absolute: false),
            ),
        ];
    }
}
