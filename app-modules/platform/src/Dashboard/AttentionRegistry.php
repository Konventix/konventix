<?php

declare(strict_types=1);

namespace Konventix\Platform\Dashboard;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use Throwable;

/**
 * The dashboard's "needs attention" list (#503): every module's
 * providers, asked for one actor and the selected brands.
 *
 * A provider is asked only when its module is on for a selected brand and
 * its Query is the actor's to run (`canQuery`) — visibility follows the
 * read's capability (ADR-0015). Each provider runs inside a failure guard: a
 * provider that throws is reported and loses its own items, the rest of the
 * list stays. Items with nothing to do (count below one) are dropped, so an
 * empty list means "Alles erledigt". Warnings come first; otherwise the
 * list keeps registration order.
 *
 * A singleton holding boot-time registrations only.
 */
final class AttentionRegistry
{
    /** @var list<AttentionProvider> */
    private array $providers = [];

    public function add(AttentionProvider $provider): void
    {
        $this->providers[] = $provider;
    }

    /**
     * @param  list<string>  $brandIds
     * @return list<AttentionProvider>
     */
    public function providersFor(Actor $actor, array $brandIds): array
    {
        $gate = app(ModuleGate::class);
        $dispatcher = app(ActionDispatcher::class)->as($actor);

        return array_values(array_filter(
            $this->providers,
            function (AttentionProvider $provider) use ($gate, $dispatcher, $brandIds): bool {
                foreach ($brandIds as $brandId) {
                    if ($gate->isActiveForBrand($provider->module(), $brandId)) {
                        return $dispatcher->canQuery($provider->query());
                    }
                }

                return false;
            },
        ));
    }

    /**
     * @param  list<string>  $brandIds
     * @return list<AttentionItem>
     */
    public function itemsFor(Actor $actor, array $brandIds): array
    {
        $items = [];

        foreach ($this->providersFor($actor, $brandIds) as $provider) {
            try {
                $offered = $provider->items($actor, $brandIds);
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            foreach ($offered as $item) {
                if ($item->count > 0) {
                    $items[] = $item;
                }
            }
        }

        // usort is stable (PHP 8): equal severities keep registration order.
        usort($items, fn (AttentionItem $a, AttentionItem $b): int => ($a->severity === AttentionItem::SEVERITY_WARNING ? 0 : 1)
            <=> ($b->severity === AttentionItem::SEVERITY_WARNING ? 0 : 1));

        return $items;
    }
}
