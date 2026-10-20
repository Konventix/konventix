<?php

declare(strict_types=1);

namespace Konventix\Platform\Dashboard;

use InvalidArgumentException;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The console dashboard's cards (#503), filled at boot through
 * `ModuleServiceProvider::registerDashboardCards()` — not `SlotRegistry`,
 * which gates on the ambient brand (there is none on the admin host) and
 * knows no endpoint or Query (addendum §7).
 *
 * A singleton holding boot-time registrations only; `visibleFor()` resolves
 * the gate and the dispatcher at call time (.ai/rules/providers.md).
 */
final class DashboardCards
{
    /** @var array<string, DashboardCard> */
    private array $cards = [];

    public function add(DashboardCard $card): void
    {
        if (isset($this->cards[$card->key])) {
            throw new InvalidArgumentException("Dashboard card {$card->key} is registered twice.");
        }

        $this->cards[$card->key] = $card;
    }

    /**
     * @return list<DashboardCard>
     */
    public function all(): array
    {
        return array_values($this->cards);
    }

    /**
     * The cards the request's actor may read for these brands: the module is
     * on for at least one of them and the card's Query is theirs to run.
     * Ordered by zone, then `order`, then key.
     *
     * @param  list<string>  $brandIds
     * @return list<DashboardCard>
     */
    public function visibleFor(array $brandIds): array
    {
        $gate = app(ModuleGate::class);
        $dispatcher = app(ActionDispatcher::class);

        $visible = array_values(array_filter(
            $this->cards,
            function (DashboardCard $card) use ($gate, $dispatcher, $brandIds): bool {
                // Step 5 (R70): the operator zone is the operator's.
                if ($card->zone === DashboardCard::ZONE_OPERATOR && ! app(ConsoleScope::class)->isOperatorUser()) {
                    return false;
                }

                foreach ($brandIds as $brandId) {
                    if ($gate->isActiveForBrand($card->module, $brandId)) {
                        return $dispatcher->canQuery($card->query);
                    }
                }

                return false;
            },
        ));

        usort($visible, fn (DashboardCard $a, DashboardCard $b): int => [array_search($a->zone, DashboardCard::ZONES, true), $a->order, $a->key]
            <=> [array_search($b->zone, DashboardCard::ZONES, true), $b->order, $b->key]);

        return $visible;
    }
}
