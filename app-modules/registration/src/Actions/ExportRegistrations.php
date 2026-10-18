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
use Konventix\Registration\Actions\Concerns\ChecksConsoleBrand;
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
 * Row rule (addendum §2.2): a resolved console scope, and the filter's
 * brand, when it names one, inside that scope; a system actor passes. With
 * no brand filter the export spans the whole scope, which
 * `RegistrationExportQuery` narrows to anyway. A brand user's filter is
 * their selected brand, so it is always inside.
 */
final class ExportRegistrations implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public function __construct(private readonly AuditRecorder $auditRecorder) {}

    public static function capability(): BackedEnum
    {
        return Permission::ExportRegistrations;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        if (! app(ConsoleScope::class)->isResolved()) {
            return false;
        }

        $filters = $arguments[0] ?? $arguments['filters'] ?? [];
        $brand = is_array($filters) ? ($filters['brand'] ?? null) : null;

        return ! is_string($brand) || $brand === '' || $this->mayActOnBrand($actor, $brand);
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
