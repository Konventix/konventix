<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use BackedEnum;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Registration\Enums\Permission;

/**
 * The CSV export of the registration list, as an operation (addendum R9):
 * pulling every registrant's name and e-mail out of the system changes
 * nothing, so there is no domain event to subscribe to — and it is exactly
 * the kind of access worth having a record of. This Action records it; the
 * controller then streams the rows it read through `RegistrationExportQuery`.
 * Recorded before the stream starts, because a download that dies halfway
 * still happened.
 *
 * Row rule: a resolved console scope; a system actor passes. The filter's
 * brand is not checked here (today's behaviour, kept): the rows come from
 * `RegistrationExportQuery`, which has already narrowed them to the scope,
 * so a brand filter outside it exports no rows instead of answering 403,
 * and a brand user's filter is their selected brand anyway.
 */
final class ExportRegistrations implements AuthorizesRows, AuthorizingAction
{
    public function __construct(private readonly AuditRecorder $auditRecorder) {}

    public static function capability(): BackedEnum
    {
        return Permission::ExportRegistrations;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System || app(ConsoleScope::class)->isResolved();
    }

    /**
     * @param  array<string, string|null>  $filters  `brand`, `event`, `status`, `search` as the list resolved them
     */
    public function handle(array $filters, int $rows): void
    {
        $this->auditRecorder->record(
            action: 'registration.registrations.exported',
            context: [
                'brand' => $filters['brand'] ?? null,
                'event' => $filters['event'] ?? null,
                'status' => $filters['status'] ?? null,
                'search' => $filters['search'] ?? null,
                'rows' => $rows,
            ],
        );
    }
}
