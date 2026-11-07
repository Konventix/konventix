<?php

declare(strict_types=1);

use Konventix\Commerce\Actions\BookPayment;
use Konventix\Commerce\Actions\RefundOrder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\ChecksMoneyLimit;
use Konventix\Platform\Authorization\MovesMoney;
use Konventix\Registration\Actions\ReduceRegistrationQuantity;

/**
 * #743: "any money path a token could reach without the check is a bug". The
 * dispatcher refuses a token every `MovesMoney` Action that does not check the
 * limit, so a new Action under a money capability must be marked or listed
 * here as not moving money, with the reason. A forgotten Action fails this test
 * instead of being open to tokens.
 */
it('marks every Commerce Action under a money capability, or names why it is exempt', function (): void {
    $exempt = [
        'ReturnOrderStock' => 'puts stock back; no money moves and no amount owed changes',
        'DrawCreditNoteNumber' => 'draws a number from a series',
        'SendCreditNoteMail' => 'mails a document that exists',
        'ExtendSettlementDeadline' => 'moves a date, not an amount',
        'RemindDeferredPayment' => 'mails a reminder',
        'SendSettlementInstructions' => 'mails payment instructions',
        'RecordPaymentFailure' => 'records that a payment did not happen',
        'CancelUnpaidOrder' => 'a pending order with no succeeded payment and no hosted checkout: no provider call, nothing refunded; the cancellation credit note only voids the unpaid Rechnung (#744, operator 2026-11-06)',
    ];
    $money = [Permission::IssueRefunds->value, Permission::BookPayment->value, Permission::IssueCreditNotes->value];
    $unmarked = [];

    foreach (glob(__DIR__.'/../src/Actions/*.php') ?: [] as $file) {
        $class = 'Konventix\\Commerce\\Actions\\'.basename($file, '.php');

        if (! is_subclass_of($class, AuthorizingAction::class)) {
            continue;
        }

        if (in_array($class::capability()->value, $money, true) && ! is_subclass_of($class, MovesMoney::class) && ! isset($exempt[basename($file, '.php')])) {
            $unmarked[] = $class;
        }
    }

    expect($unmarked)->toBe([]);
});

it('knows which Actions apply the limit themselves', function (): void {
    expect(is_subclass_of(RefundOrder::class, ChecksMoneyLimit::class))->toBeTrue()
        // Marks an order paid without money moving: open to tokens, the order's gross counts against the limit (#744).
        ->and(is_subclass_of(BookPayment::class, ChecksMoneyLimit::class))->toBeTrue()
        ->and(is_subclass_of(BookPayment::class, MovesMoney::class))->toBeTrue()
        // Refunds through a queued listener: closed to tokens until the refund can be pre-flighted.
        ->and(is_subclass_of(ReduceRegistrationQuantity::class, MovesMoney::class))->toBeTrue()
        ->and(is_subclass_of(ReduceRegistrationQuantity::class, ChecksMoneyLimit::class))->toBeFalse();
});
