<?php

declare(strict_types=1);

namespace Konventix\Messaging\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Konventix\Messaging\Dashboard\MailQuotaBudgets;
use Konventix\Messaging\Data\MailQuotaCardData;
use Konventix\Messaging\Queries\MailSettingsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * `GET /admin/dashboard/messaging/mail-quota` (step-5 §6, R70, §11.3): the
 * sending budgets of every brand in the console scope — for the operator
 * user the zone is offered to, the whole operator — whatever brand is picked.
 * A brand with its own transport has its own budget; the rest share the
 * operator's one.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class MailQuotaCardController
{
    public function __invoke(ActionDispatcher $dispatcher, ConsoleScope $scope, MailQuotaBudgets $budgets): JsonResponse
    {
        // Pure capability gate: the sender settings' Query is never run.
        $dispatcher->query(MailSettingsQuery::class);

        return response()->json(new MailQuotaCardData($budgets->for($scope->brandIds(), $scope->brandNames())));
    }
}
