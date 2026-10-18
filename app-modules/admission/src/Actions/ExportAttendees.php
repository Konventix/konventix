<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\EventSummary;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Records that the attendee list of an event left the system as a CSV (#103,
 * addendum R9). Pulling every guest's name out changes nothing in Admission,
 * so there is no domain event for Compliance's subscriber to hear: the export
 * records itself. The controller dispatches this before the stream starts,
 * because a download that dies halfway still happened, and a refused one
 * (403, 404) records nothing.
 *
 * `$context` carries the list's own filters, search, sort and direction and
 * the row count (`presence`, `view`, `ticket_type`, `seat_type`, `search`,
 * `sort`, `dir`, `rows`), never a row. The actor is the dispatcher's
 * (`AuditRecorder` reads `ActorContext`).
 */
final class ExportAttendees implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public function __construct(private readonly AuditRecorder $auditRecorder) {}

    public static function capability(): BackedEnum
    {
        return Permission::CheckInAttendees;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function handle(EventSummary $event, array $context): void
    {
        $this->auditRecorder->record(
            action: 'admission.attendees.exported',
            subjectId: $event->event_id,
            brandId: $event->brand_id,
            context: $context,
        );
    }
}
