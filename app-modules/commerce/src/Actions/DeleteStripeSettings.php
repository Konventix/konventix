<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleOperator;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\StripeSettings;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Clears the console-entered keys. Not a disconnect: the environment pair, if
 * this deployment has one, takes over again the moment the row is gone —
 * which is exactly the fallback half of ADR-0058 point 2, and why clearing is
 * safe to offer.
 */
final class DeleteStripeSettings implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleOperator;

    public function __construct(private readonly AuditRecorder $auditRecorder) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageSettlementAccount;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnOperator($actor, (string) ($arguments[0] ?? $arguments['operatorId'] ?? ''));
    }

    public function handle(string $operatorId): void
    {
        StripeSettings::query()->where('operator_id', $operatorId)->delete();

        // Recorded even when there was nothing to delete: an attempt to take
        // this instance's keys out is worth the same line in the trail as
        // putting them in.
        $this->auditRecorder->record(
            action: 'commerce.stripe-settings.cleared',
            subjectId: $operatorId,
        );
    }
}
