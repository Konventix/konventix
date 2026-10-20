<?php

declare(strict_types=1);

namespace Konventix\Identity\Listeners;

use Konventix\Identity\Actions\ClearEmailUndeliverable;
use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\UndeliverableReason;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Events\RecipientSuppressionLifted;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Throwable;

/**
 * #529, #562: a lifted mail suppression clears the bounce mark - `hard_bounce`
 * or `soft_bounce_repeated` - of the account holding that address, and only
 * that mark. `RecipientSuppressionLifted`
 * carries no reason, so the stored mark decides (`ClearEmailUndeliverable`'s
 * `$onlyIfReason`): an `operator` mark stays. Any account state is cleared -
 * a mark must not outlive an unlock. A recipient-bound lift (no address) is
 * ignored, like its Added counterpart. Known limit: Identity cannot see
 * whether another brand's suppression for the address is still live (that
 * would mean reading Messaging); if one is, the next send to it is refused
 * again but no new event follows.
 */
final class ClearUndeliverableOnSuppressionLifted
{
    public function handle(RecipientSuppressionLifted $event): void
    {
        if ($event->channel !== Channel::Mail->value || $event->email === null || trim($event->email) === '') {
            return;
        }

        $accounts = User::query()
            ->whereNotNull('email_undeliverable_at')
            ->whereIn('email_undeliverable_reason', UndeliverableReason::bounceReasonValues())
            ->whereRaw('lower(email) = ?', [mb_strtolower(trim($event->email))])
            ->get();

        foreach ($accounts as $user) {
            // Same as the Added listener: Messaging's row is already saved.
            // The account's own stored reason is the condition, so a mark
            // that changed in between (to `operator`) is left alone.
            try {
                app(ActionDispatcher::class)
                    ->as(Actor::system(MarkUndeliverableOnSuppression::ACTOR))
                    ->dispatch(ClearEmailUndeliverable::class, $user, (string) $user->email_undeliverable_reason);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
