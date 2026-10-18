<?php

declare(strict_types=1);

namespace Konventix\Messaging\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Messaging\Dashboard\MailQuotaBudgets;
use Konventix\Messaging\Dashboard\MailsSentPerBucket;
use Konventix\Messaging\Data\MailsSentCardData;
use Konventix\Messaging\Queries\MailsSentQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Dashboard\DashboardCache;
use Konventix\Platform\Dashboard\DashboardPeriod;
use Konventix\Platform\Dashboard\DashboardSelection;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The "Mails versendet" dashboard card's figures (#504): mails sent per
 * bucket for the dashboard's selected brands (cached five minutes per
 * brand) and the sending budgets behind them (live).
 *
 * The Query is dispatched before anything is read or cached, so a person
 * without `messaging.view-message-log` gets 403 even when another reader
 * has warmed the cache. Every dependency is method-injected: the selection,
 * the scope and the cache are request-bound, and a controller instance
 * outlives the request under Octane.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class MailsSentCardController
{
    public function __invoke(
        Request $request,
        ActionDispatcher $dispatcher,
        DashboardSelection $selection,
        DashboardCache $cache,
        MailsSentPerBucket $perBucket,
        MailQuotaBudgets $budgets,
        ConsoleScope $scope,
    ): JsonResponse {
        $brandIds = $selection->brandIds();
        $sent = $dispatcher->query(MailsSentQuery::class, $brandIds);
        $period = DashboardPeriod::fromRequest($request, $selection->timezone());
        $names = $scope->brandNames();

        $perBrand = $cache->remember(
            'messaging',
            'mails-sent',
            $brandIds,
            $period,
            fn (string $brandId): array => $perBucket->forBrand($sent, $brandId, $period),
        );

        return response()->json(MailsSentCardData::of($period, $perBrand, $names, $budgets->for($brandIds, $names)));
    }
}
