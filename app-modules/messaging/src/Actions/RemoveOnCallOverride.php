<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Messaging\Actions\Concerns\ChecksNoticeChainOperator;
use Konventix\Messaging\Actions\Concerns\SerialisesNoticeChainEdits;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\OnCallOverride;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Removes one on-call exception (#649 AP6); the pattern applies in its range
 * again. Idempotent: a second removal finds nothing to do.
 */
final class RemoveOnCallOverride implements AuthorizesRows, AuthorizingAction
{
    use ChecksNoticeChainOperator;
    use SerialisesNoticeChainEdits;

    public function __construct(private readonly AuditRecorder $audit) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageNoticeChains;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        foreach ($arguments as $argument) {
            if ($argument instanceof OnCallOverride) {
                return $this->mayActForOperator($actor, (string) ($argument->getAttributes()['operator_id'] ?? ''));
            }
        }

        return false;
    }

    public function handle(OnCallOverride $override): void
    {
        DB::transaction(function () use ($override): void {
            $this->serialiseNoticeChains($override->operator_id);

            if (! OnCallOverride::query()->whereKey($override->getKey())->exists()) {
                return;
            }

            $override->delete();

            $this->audit->record(
                action: 'messaging.on-call-override.removed',
                subjectId: $override->operator_id,
                context: [
                    'starts_at' => $override->starts_at->utc()->toIso8601String(),
                    'ends_at' => $override->ends_at->utc()->toIso8601String(),
                    'gap' => $override->user_id === null,
                ],
            );
        });
    }
}
