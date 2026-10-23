<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\MissingActor;
use Konventix\Resources\Actions\SetRowGroupName;
use Konventix\Resources\Data\RowGroupFormData;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\SeatRow;
use Konventix\Resources\Queries\MySeatClaimQuery;

/**
 * The group-name field on "Meine Registrierung" (slot `registration.mine.show`,
 * ADR-0090, D-RES-14): present only for a row ticket the signed-in person is the
 * registrant of — `MySeatClaimQuery` is the whole decision, as for the seat
 * summary — and editable until the event starts, and not at all once it is
 * closed (D-RES-15, ADR-0092).
 */
final class BuildRowGroupForm
{
    public function __construct(private readonly ActionDispatcher $dispatcher) {}

    public function handle(string $registrationId): ?RowGroupFormData
    {
        try {
            $claim = $this->dispatcher->query(MySeatClaimQuery::class, $registrationId)->first();
        } catch (MissingActor) {
            return null;
        }

        if ($claim === null || ! $claim->isRowClaim()) {
            return null;
        }

        $window = ResourceEventWindow::forEvent($claim->brand_id, $claim->event_id);
        $label = $claim->seat_row_id === null
            ? null
            : SeatRow::withoutBrandScope()->withTrashed()->whereKey($claim->seat_row_id)->value('label');

        return new RowGroupFormData(
            registrationId: $claim->registration_id,
            groupName: $claim->group_name,
            rowLabel: is_string($label) ? $label : null,
            canEdit: $window === null || (! $window->hasStarted() && ! $window->isClosed()),
            maxLength: SetRowGroupName::MAX_LENGTH,
        );
    }
}
