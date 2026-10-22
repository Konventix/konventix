<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Resources\Queries\PlansViewQuery;

/**
 * The props of the seat locator the check-in desks carry (D-RES-04, F3c):
 * Resources' contribution to Admission's `admission.entrance.check-in` and
 * Competition's `competition.desk.check-in` slots, rendered by
 * `resources/SeatLocatorPanel`. The panel fetches its own data from
 * `SeatLocationController` and `PlanViewController::data` (ADR-0004: the host
 * never reads Resources); what it gets here is only what the server can
 * decide before the page is drawn — whether to draw anything.
 *
 * `available` is the viewer's `view-resources` and a published plan for the
 * event. Without it the panel renders nothing at all and asks for nothing,
 * so a desk account that may check people in but not look at the hall sees
 * no error and the console logs no denied read per scan. `canQuery()` never
 * audits. Rendered under the authority of the host page: no capability of its
 * own beyond that decision.
 */
final class BuildSeatLocatorSlot
{
    public function __construct(private readonly ActionDispatcher $dispatcher) {}

    /**
     * @param  array<string, mixed>  $context  `eventId`, `brandId` (the host sets both)
     * @param  'admission'|'user'  $kind  what the host hands the panel to look up: tickets or people
     * @param  string  $surface  the device-memory key of this desk's last view
     * @return array{eventId: string, kind: string, surface: string, available: bool}
     */
    public function handle(array $context, string $kind, string $surface): array
    {
        $eventId = is_string($context['eventId'] ?? null) ? $context['eventId'] : '';
        $brandId = is_string($context['brandId'] ?? null) ? $context['brandId'] : '';

        return [
            'eventId' => $eventId,
            'kind' => $kind,
            'surface' => $surface,
            'available' => $eventId !== '' && $brandId !== '' && $this->available($eventId, $brandId),
        ];
    }

    private function available(string $eventId, string $brandId): bool
    {
        if (! $this->dispatcher->canQuery(PlansViewQuery::class)) {
            return false;
        }

        return $this->dispatcher->query(PlansViewQuery::class, [$brandId])
            ->where('event_id', $eventId)
            ->whereNotNull('published_at')
            ->exists();
    }
}
