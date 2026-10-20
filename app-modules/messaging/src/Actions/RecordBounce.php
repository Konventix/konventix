<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Konventix\Messaging\Bounces\BounceKind;
use Konventix\Messaging\Bounces\BounceSuppressionReason;
use Konventix\Messaging\Bounces\Classification;
use Konventix\Messaging\Bounces\RecordedBounce;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Events\MessageBounced;
use Konventix\Messaging\Models\MailBounce;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\Suppression;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * Records one attributed bounce and acts on it (#562 §7.4). Inner Action
 * (R7): only the system actor `messaging:bounces` dispatches it, from the
 * shared `Bounces\BounceProcessor` (collector and ingest command alike).
 *
 * 1. In a transaction: find by `bounce_key` (D15); if absent, insert the row
 *    with brand, message, recipient and address from the delivery row (D5),
 *    refine the delivery `sent` → `bounced` (D30) and announce
 *    `MessageBounced` after commit.
 * 2. Outside it (D16), unless the row already links a suppression: a hard
 *    bounce suppresses the address; a soft one does when it is the
 *    `soft_threshold`-th distinct delivery with a soft bounce for that
 *    address within `soft_window_days` before this bounce's arrival and
 *    after the latest lift of a suppression for it. The
 *    suppression `AddSuppression` answers (new, or the live one it met) is
 *    linked on the row. `AddSuppression` fires its event with plain
 *    `event()` and Identity's listener writes and mails synchronously, which
 *    is why it never runs inside the transaction; it is idempotent, so a
 *    re-read re-runs a missing effect safely.
 */
final class RecordBounce implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public const string ACTOR = 'messaging:bounces';

    public function handle(MessageRecord $record, Classification $classification, string $bounceKey, string $mailbox, CarbonImmutable $receivedAt): RecordedBounce
    {
        if (! $classification->isBounce()) {
            throw new InvalidArgumentException('Only a hard or soft bounce is recorded.');
        }

        if ($classification->source === null) {
            throw new InvalidArgumentException('A recorded bounce names its source (dsn or heuristic).');
        }

        $kind = $classification->kind;
        $now = CarbonImmutable::now();
        $receivedAt = $receivedAt->greaterThan($now) ? $now : $receivedAt;

        /** @var array{0: MailBounce, 1: bool} $outcome */
        $outcome = DB::transaction(function () use ($record, $classification, $kind, $bounceKey, $mailbox, $receivedAt): array {
            $existing = MailBounce::withoutBrandScope()->where('bounce_key', $bounceKey)->first();

            if ($existing !== null) {
                return [$existing, false];
            }

            $bounce = new MailBounce([
                'message_id' => (string) $record->getKey(),
                'recipient_id' => $record->recipient_id,
                'address' => $record->recipient_email,
                'kind' => $kind->value,
                'status_code' => $classification->statusCode,
                'source' => $classification->source,
                'diagnostic' => $classification->diagnostic === null ? null : mb_substr($classification->diagnostic, 0, 500),
                'mailbox' => $mailbox,
                'bounce_key' => $bounceKey,
                'received_at' => $receivedAt,
            ]);
            // brand_id from the delivery row, never ambient context (ADR-0010).
            try {
                // Nested transaction = savepoint: Postgres aborts the outer one on a violation.
                DB::transaction(fn () => $bounce->forceFill(['brand_id' => $record->brand_id])->save());
            } catch (UniqueConstraintViolationException $e) {
                // A concurrent collector recorded this key between our lookup and insert.
                $winner = MailBounce::withoutBrandScope()->where('bounce_key', $bounceKey)->first();

                if ($winner === null) {
                    throw $e;
                }

                return [$winner, false];
            }

            $this->refineDeliveryStatus($record, $kind);

            AfterCommit::dispatch(new MessageBounced(
                messageId: (string) $record->getKey(),
                brandId: (string) $record->brand_id,
                recipientId: $record->recipient_id,
                bounceType: $kind->value,
                statusCode: $classification->statusCode,
                bouncedAt: $receivedAt->toIso8601String(),
            ));

            return [$bounce, true];
        });

        [$bounce, $inserted] = $outcome;

        if ($bounce->suppression_id === null) {
            $this->applyEffect($bounce);
        }

        return new RecordedBounce($bounce->refresh(), $inserted);
    }

    /**
     * D30: `sent` → `bounced` only; a later hard bounce raises `soft_bounce`
     * to `hard_bounce`, nothing lowers it.
     */
    private function refineDeliveryStatus(MessageRecord $record, BounceKind $kind): void
    {
        $reason = $kind === BounceKind::Hard ? 'hard_bounce' : 'soft_bounce';

        MessageRecord::withoutBrandScope()
            ->whereKey($record->getKey())
            ->where('status', MessageStatus::Sent->value)
            ->update(['status' => MessageStatus::Bounced->value, 'status_reason' => $reason]);

        if ($kind === BounceKind::Hard) {
            MessageRecord::withoutBrandScope()
                ->whereKey($record->getKey())
                ->where('status', MessageStatus::Bounced->value)
                ->where('status_reason', 'soft_bounce')
                ->update(['status_reason' => 'hard_bounce']);
        }
    }

    private function applyEffect(MailBounce $bounce): void
    {
        $reason = $bounce->kind === BounceKind::Hard->value
            ? BounceSuppressionReason::HardBounce
            : ($this->softBouncesWithinWindow($bounce) >= (int) config('messaging.bounces.soft_threshold', 3)
                ? BounceSuppressionReason::SoftBounceRepeated
                : null);

        if ($reason === null) {
            return;
        }

        /** @var Suppression $suppression */
        $suppression = app(ActionDispatcher::class)
            ->as(Actor::system(self::ACTOR))
            ->dispatch(AddSuppression::class, $bounce->brand_id, Channel::Mail, $bounce->address, null, $reason->value);

        $bounce->forceFill(['suppression_id' => (string) $suppression->getKey()])->save();
    }

    /**
     * Distinct deliveries with a soft bounce for this address in the window
     * ending at this bounce (R8). The window starts no earlier than the
     * latest lift of a suppression for this brand and address: the bounces
     * that led to a lifted suppression are spent, so the first soft bounce
     * after "Sperre aufheben" does not suppress again on its own.
     */
    private function softBouncesWithinWindow(MailBounce $bounce): int
    {
        $until = CarbonImmutable::instance($bounce->received_at);
        $from = $until->subDays((int) config('messaging.bounces.soft_window_days', 7));
        $liftedAt = Suppression::withoutBrandScope()
            ->where('brand_id', $bounce->brand_id)
            ->where('channel', Channel::Mail)
            ->where('email', $bounce->address)
            ->whereNotNull('lifted_at')
            ->max('lifted_at');

        return MailBounce::withoutBrandScope()
            ->where('brand_id', $bounce->brand_id)
            ->where('address', $bounce->address)
            ->where('kind', BounceKind::Soft->value)
            ->whereBetween('received_at', [$from, $until])
            ->when($liftedAt !== null, fn ($query) => $query->where('received_at', '>', $liftedAt))
            ->distinct()
            ->count('message_id');
    }
}
