<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Order;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Messaging\Actions\ResolveBrandTimezone;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use RuntimeException;
use Throwable;

/**
 * An operator reminds a payer to pay a bank-transfer order (#359): the
 * `commerce.payment-reminder` mail with the transfer details, sent only when a
 * person asks (ADR-0071 point 7 — never a sweep).
 *
 * At most one reminder per order per calendar day in the brand's own
 * timezone; a second is refused with the time of the first. The day is
 * claimed under the order lock before the mail goes out, so two clicks cannot
 * both send, and given back if the mail cannot be sent (no payer address) or throws.
 * Only a pending order with an open **bank-transfer** payment is reminded: a
 * door payment has no remote payer to write to. Audited with the due day.
 */
final class RemindDeferredPayment implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public const string AUDIT_ACTION = 'commerce.order.payment-reminded';

    public function __construct(
        private readonly SendSettlementInstructions $instructions,
        private readonly ResolveBrandTimezone $brandTimezone,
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

    /**
     * Whether a reminder could go out for this order today; the console shows
     * its button on the same answer.
     */
    public static function isRemindable(Order $order): bool
    {
        return self::refusal($order) === null;
    }

    public function handle(Order $order): Order
    {
        $zone = $this->brandTimezone->handle((string) $order->brand_id);
        $previous = null;

        $locked = DB::transaction(function () use ($order, &$previous): Order {
            $locked = Order::withoutBrandScope()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            $refusal = self::refusal($locked);

            if ($refusal !== null) {
                throw new RuntimeException($refusal);
            }

            $previous = $locked->settlement_reminded_at;

            $locked->forceFill(['settlement_reminded_at' => now()])->save();

            return $locked;
        });

        try {
            $sent = $this->instructions->handle($locked, SendSettlementInstructions::REMIND_BANK_TRANSFER);
        } catch (Throwable $e) {
            // A mail that threw is a mail that did not go: give the day back
            // so the operator can try again. The failure is reported, and the
            // console reads it as a refusal on the order, not as a 500.
            $locked->forceFill(['settlement_reminded_at' => $previous])->save();

            report($e);

            throw new RuntimeException(__('The reminder could not be sent. Try again in a moment.'), previous: $e);
        }

        if (! $sent) {
            $locked->forceFill(['settlement_reminded_at' => $previous])->save();

            throw new RuntimeException(__('The reminder could not be sent: the payer has no email address to write to.'));
        }

        $actor = app(ActorContext::class)->current();

        $this->auditRecorder->record(
            action: self::AUDIT_ACTION,
            subjectId: (string) $locked->getKey(),
            brandId: (string) $locked->brand_id,
            context: [
                'due_on' => $locked->settlement_due_on?->toDateString(),
                'day' => now($zone)->toDateString(),
            ],
            actorUserId: match (true) {
                $actor === null, $actor->type === ActorType::System => null,
                $actor->type === ActorType::User => $actor->id,
                default => $actor->onBehalfOfUserId(),
            },
        );

        $order->setRawAttributes($locked->getAttributes());
        $order->syncOriginal();

        return $order;
    }

    private static function refusal(Order $order): ?string
    {
        if ($order->isLegacy()) {
            return "Order [{$order->id}] was settled outside this instance ({$order->legacy_source}); no reminder can be sent here.";
        }

        if ($order->status !== OrderStatus::Pending
            || ! $order->awaitsBankTransfer()) {
            return __('Only an order that waits for a bank transfer can be reminded.');
        }

        $remindedAt = $order->settlement_reminded_at;

        if ($remindedAt !== null) {
            $zone = app(ResolveBrandTimezone::class)->handle((string) $order->brand_id);

            if ($remindedAt->copy()->setTimezone($zone)->toDateString() === now($zone)->toDateString()) {
                return __('A reminder for this order was already sent today.');
            }
        }

        return null;
    }
}
