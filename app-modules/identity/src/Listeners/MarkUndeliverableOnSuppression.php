<?php

declare(strict_types=1);

namespace Konventix\Identity\Listeners;

use Konventix\Identity\Actions\MarkEmailUndeliverable;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\UndeliverableReason;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Events\RecipientSuppressionAdded;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Throwable;

/**
 * #529, #562: a hard bounce or repeated soft bounces on the mail channel
 * for the address an active account holds right now marks that account's
 * address undeliverable. Everything it
 * needs is in the event and in Identity's own `users` table - it never reads
 * Messaging's suppression table (ADR-0004).
 *
 * Ignored: another channel or any reason but the two bounce reasons
 * (`UndeliverableReason::bounceReasons()`), a recipient-bound suppression (no
 * address), an account that is not Active (U5), and an address the account
 * no longer has (a bounce on an old address changes nothing). The address is
 * compared case-insensitively - the operator types the suppression, the
 * account typed its address, and neither is normalised. Several accounts can
 * hold the same address in different casing (uniqueness is case-sensitive);
 * each is marked. The account is operator-wide, so a bounce recorded for one
 * brand marks it everywhere.
 *
 * Idempotent: `MarkEmailUndeliverable` answers false for a marked account and
 * sends nothing, so redelivery and a second brand's suppression are harmless.
 * Robust: it runs inside Messaging's `AddSuppression` after the row is saved,
 * so a failure per account is reported (`report($e)`), never rethrown - the
 * operator's suppression must not look failed because Identity could not mark.
 * Dispatched as a named system actor (ADR-0015) and resolved at call time -
 * the dispatcher and its actor are not constructor context
 * (.ai/rules/listeners.md).
 */
final class MarkUndeliverableOnSuppression
{
    public const string ACTOR = 'identity:mail-bounce';

    public function handle(RecipientSuppressionAdded $event): void
    {
        $reason = UndeliverableReason::bounceReason($event->reasonCode);

        if ($event->channel !== Channel::Mail->value
            || $reason === null
            || $event->email === null
            || trim($event->email) === '') {
            return;
        }

        $accounts = User::query()
            ->where('state', AccountState::Active->value)
            ->whereRaw('lower(email) = ?', [mb_strtolower(trim($event->email))])
            ->get();

        foreach ($accounts as $user) {
            // Runs inside Messaging's `AddSuppression`, after its row is
            // saved: a failure here is reported, never allowed to make the
            // operator's suppression look failed.
            try {
                app(ActionDispatcher::class)
                    ->as(Actor::system(self::ACTOR))
                    ->dispatch(MarkEmailUndeliverable::class, $user, $reason->value);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
