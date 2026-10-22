<?php

declare(strict_types=1);

namespace Konventix\Resources\Seating;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Seating\RowHoldRequest;
use Konventix\Platform\Seating\RowHoldResult;
use Konventix\Platform\Seating\RowSeating;
use Konventix\Resources\Actions\HoldRowForRegistration;
use Konventix\Resources\Support\FittingSeatRows;

/**
 * Resources' binding of Platform's `Seating\RowSeating` (#612, ADR-0090):
 * Registration asks with scalars at a row ticket's submission, and this
 * module answers from its own rows and bookings. The hold is an Action
 * (`HoldRowForRegistration`), dispatched as the system actor
 * `resources:row-hold`: the buyer was authorized by the submission, and
 * which row they get is not their choice.
 *
 * Module-gated per brand, read at call time (the submission may run on any
 * host): a brand without Resources has no rows — none fit, none is taken —
 * so its row tickets read sold out, the same answer as Platform's default.
 */
final readonly class ResourcesRowSeating implements RowSeating
{
    private const string MODULE = 'resources';

    public function __construct(private ActionDispatcher $dispatcher) {}

    public function fittingRows(string $brandId, string $eventId, array $resourceTypeIds, int $minSeats, int $maxSeats): int
    {
        if (! app(ModuleGate::class)->isActiveForBrand(self::MODULE, $brandId)) {
            return 0;
        }

        return app(FittingSeatRows::class)->count($brandId, $eventId, $resourceTypeIds, $minSeats, $maxSeats);
    }

    public function holdRow(RowHoldRequest $request): ?RowHoldResult
    {
        if (! app(ModuleGate::class)->isActiveForBrand(self::MODULE, $request->brandId)) {
            return null;
        }

        /** @var RowHoldResult|null */
        return $this->dispatcher
            ->as(Actor::system('resources:row-hold'))
            ->dispatch(HoldRowForRegistration::class, $request);
    }
}
