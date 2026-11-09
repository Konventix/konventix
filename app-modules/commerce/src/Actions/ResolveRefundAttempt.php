<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use InvalidArgumentException;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\RefundAttempt;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\MovesMoney;

/**
 * Settles a reduction's refund attempt that has no recorded outcome (#749), after
 * a person looked at the provider's dashboard.
 *
 * - `not_paid`: nothing moved. The row goes, so replaying the reduction may ask the provider again.
 * - `paid`: the money did move. The row stays as `paid` and keeps blocking, so the
 *   provider is never asked again; recording it on the order is the person's next step.
 *
 * `MovesMoney` and no `ChecksMoneyLimit`: a token is refused. It does not move money
 * itself, but it decides whether money may move again. A person or the system only.
 */
final class ResolveRefundAttempt implements AuthorizesRows, AuthorizingAction, MovesMoney
{
    public const string PAID = 'paid';

    public const string NOT_PAID = 'not_paid';

    public const string AUDIT_RESOLVED = 'commerce.refund-attempt.resolved';

    public function __construct(private readonly AuditRecorder $audit) {}

    public static function capability(): BackedEnum
    {
        return Permission::IssueRefunds;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type !== ActorType::ApiToken;
    }

    /**
     * @param  string  $outcome  `paid` or `not_paid`
     *
     * @throws InvalidArgumentException for an unknown outcome or an attempt that is not waiting
     */
    public function handle(string $attemptId, string $outcome): void
    {
        if (! in_array($outcome, [self::PAID, self::NOT_PAID], true)) {
            throw new InvalidArgumentException('The outcome is paid or not_paid.');
        }

        $attempt = RefundAttempt::withoutBrandScope()->whereKey($attemptId)->where('status', RefundAttempt::ASKED)->first();

        if ($attempt === null) {
            throw new InvalidArgumentException('This refund attempt is not waiting for a decision.');
        }

        if ($outcome === self::PAID) {
            $attempt->forceFill(['status' => RefundAttempt::PAID])->save();
        } else {
            $attempt->delete();
        }

        $this->audit->record(
            action: self::AUDIT_RESOLVED,
            subjectId: $attempt->order_id,
            brandId: $attempt->brand_id,
            context: ['attempt_id' => $attempt->getKey(), 'attempt_key' => $attempt->attempt_key, 'outcome' => $outcome],
        );
    }
}
