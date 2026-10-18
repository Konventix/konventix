<?php

declare(strict_types=1);

namespace Konventix\Messaging\Dashboard;

use Konventix\Messaging\Data\MailQuotaBudgetData;
use Konventix\Messaging\Mail\MailQuota;

/**
 * The sending budgets behind the selected brands (#504, addendum §7): a
 * brand with its own SMTP transport has its own; every other brand shares
 * the application mailer's `default` budget, which is listed once, as
 * shared, with the names of the selected brands on it. Usage is the
 * current hour (UTC clock hour) and the budget's current day, read live
 * from `MailQuota`'s counters — there is no monthly quota to show.
 */
final readonly class MailQuotaBudgets
{
    public function __construct(private MailQuota $quota) {}

    /**
     * @param  list<string>  $brandIds
     * @param  array<string, string>  $brandNames
     * @return list<MailQuotaBudgetData>
     */
    public function for(array $brandIds, array $brandNames): array
    {
        $scopes = [];
        $members = [];

        foreach ($brandIds as $brandId) {
            $scope = $this->quota->scopeFor($brandId);
            $scopes[$scope->key] = $scope;
            $members[$scope->key][] = $brandNames[$brandId] ?? $brandId;
        }

        $budgets = [];

        foreach ($scopes as $key => $scope) {
            $usage = $this->quota->usage($scope);

            $budgets[] = new MailQuotaBudgetData(
                key: (string) $key,
                label: $scope->shared ? __('Shared budget') : $members[$key][0],
                shared: $scope->shared,
                brandNames: $members[$key],
                hourUsed: $usage[MailQuota::WINDOW_HOUR],
                hourLimit: $scope->perHour,
                dayUsed: $usage[MailQuota::WINDOW_DAY],
                dayLimit: $scope->perDay,
                timezone: $scope->timezone,
            );
        }

        return $budgets;
    }
}
