<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Enums\Permission;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Records that an event's picking list left the system as a CSV (F5d), the way
 * `ExportAttendees` and `ExportRegistrations` record theirs: the quantities
 * per product are not personal data, but the export is a download of the
 * pre-order's whole stock position and the trail names who took it. Exporting
 * changes nothing in Commerce, so there is no domain event for the audit
 * subscriber to hear and the export records itself. The controller dispatches
 * this before the stream starts, because a download that dies halfway still
 * happened, and a refused one (403, 404) records nothing.
 *
 * Argument `[0]` is the event ULID, `[1]` the list of brand ULIDs the list was
 * read for (the brands of its orders), each inside the person's console scope;
 * `$context` carries the row and order counts, never a row. One audit row per
 * brand. Authorised with the capability the console itself needs
 * (`commerce.manage-products`, D-COM-31).
 */
final class ExportPickingList implements AuthorizingAction
{
    use ChecksConsoleBrand;

    public function __construct(private readonly AuditRecorder $auditRecorder) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageProducts;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnBrands($actor, $arguments[1] ?? []);
    }

    /**
     * @param  list<string>  $brandIds
     * @param  array<string, scalar|null>  $context
     */
    public function handle(string $eventId, array $brandIds, array $context): void
    {
        foreach ($brandIds as $brandId) {
            $this->auditRecorder->record(
                action: 'commerce.picking-list.exported',
                subjectId: $eventId,
                brandId: $brandId,
                context: $context,
            );
        }
    }
}
