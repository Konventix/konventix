<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Exceptions\InvalidSettlementDeadlineException;
use Konventix\Commerce\Exceptions\OrderRefusedException;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Settlement\PaymentWindow;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Throwable;

/**
 * An operator gives a bank-transfer payer more time (#359): the order's
 * `settlement_due_on` moves to a calendar day that is today or later in the
 * brand's own calendar. No mail goes out — the payer sees the new day on
 * their order page, and a reminder is a separate decision. Audited with the
 * old and the new day. The deadline is shown, never enforced (ADR-0071), so
 * this only changes what is shown and when the order counts as overdue.
 */
final class ExtendSettlementDeadline implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public const string AUDIT_ACTION = 'commerce.order.settlement-deadline-extended';

    public function __construct(
        private readonly PaymentWindow $window,
        private readonly AuditRecorder $auditRecorder,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::BookPayment;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    /** @param  string  $dueOn  a calendar day, `Y-m-d` */
    public function handle(Order $order, string $dueOn): Order
    {
        try {
            $day = Carbon::createFromFormat('!Y-m-d', $dueOn);
        } catch (Throwable) {
            $day = false;
        }

        if ($day === false || $day->toDateString() !== $dueOn) {
            throw new InvalidSettlementDeadlineException(__('Enter a valid date.'));
        }

        if ($dueOn < $this->window->brandToday((string) $order->brand_id)) {
            throw new InvalidSettlementDeadlineException(__('Enter a date that is not in the past.'));
        }

        $from = null;

        $locked = DB::transaction(function () use ($order, $dueOn, &$from): Order {
            $locked = Order::withoutBrandScope()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isLegacy()
                || $locked->status !== OrderStatus::Pending
                || ! $locked->awaitsBankTransfer()) {
                throw OrderRefusedException::because(__('Only an order that waits for a bank transfer has a deadline to extend.'));
            }

            $from = $locked->settlement_due_on?->toDateString();

            $locked->forceFill(['settlement_due_on' => $dueOn])->save();

            return $locked;
        });

        $actor = app(ActorContext::class)->current();

        $this->auditRecorder->record(
            action: self::AUDIT_ACTION,
            subjectId: (string) $locked->getKey(),
            brandId: (string) $locked->brand_id,
            context: ['from' => $from, 'to' => $dueOn],
            // Only a person is the audit's user; a token is named by the ambient actor (ADR-0073).
            actorUserId: $actor?->type === ActorType::User ? $actor->id : null,
        );

        $order->setRawAttributes($locked->getAttributes());
        $order->syncOriginal();

        return $order;
    }
}
