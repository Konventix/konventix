<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Konventix\Messaging\Bounces\BounceEffectFailed;
use Konventix\Messaging\Bounces\BounceInboxUnavailable;
use Konventix\Messaging\Bounces\BounceKind;
use Konventix\Messaging\Bounces\BounceMailbox;
use Konventix\Messaging\Bounces\BounceMailboxes;
use Konventix\Messaging\Bounces\BounceOutcome;
use Konventix\Messaging\Bounces\BounceProcessor;
use Konventix\Messaging\Bounces\CollectorHeartbeat;
use Konventix\Messaging\Bounces\InboxMessage;
use Konventix\Messaging\Bounces\ProcessedBounce;
use Konventix\Messaging\Contracts\BounceInbox;
use Konventix\Messaging\Contracts\BounceInboxFactory;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Platform\Observability\Metrics;
use Throwable;

/**
 * One collector run (#562 §7.2), dispatched by `messaging:collect-bounces`
 * as `messaging:bounces`. For every configured mailbox: open, make sure
 * `Processed` and `Unrecognised` exist, take up to `per_run` mails oldest
 * first until the wall-clock budget is spent (D20), hand each raw source to
 * the shared `BounceProcessor`, move it to the outcome's folder. Never
 * deletes (A3), no outer transaction.
 *
 * A mailbox-level failure (connect, auth, folder, move, other) ends that
 * mailbox's pass, is counted and logged by reason only, and the next mailbox
 * runs (D27). A mail whose recording or suppression throws stays in the
 * folder for the next run (§10.2). Labels and log context carry the mailbox
 * label and counts, never an address, host or message.
 */
final class CollectBounces implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    /** How long a mail whose recording keeps failing is retried (days). */
    private const int RETRY_DAYS = 3;

    public const array FOLDERS = [BounceOutcome::PROCESSED, BounceOutcome::UNRECOGNISED];

    public function __construct(
        private readonly BounceInboxFactory $factory,
        private readonly BounceProcessor $processor,
        private readonly CollectorHeartbeat $heartbeat,
    ) {}

    /**
     * @return list<array{mailbox: string, handled: int, hard: int, soft: int, ignored: int, unrecognised: int, unattributed: int, duplicate: int, failed: ?string, duration_ms: int}>
     */
    public function handle(): array
    {
        $mailboxes = app(BounceMailboxes::class)->all();
        $deadline = CarbonImmutable::now()->addSeconds((int) config('messaging.bounces.run_budget_seconds', 240));
        $reports = [];
        $succeeded = [];
        $attempted = [];

        foreach ($mailboxes as $mailbox) {
            // A starved mailbox is not collected and not reported clean: its
            // heartbeat keeps the old value and the stale alert can fire.
            if (CarbonImmutable::now()->greaterThanOrEqualTo($deadline)) {
                break;
            }

            $attempted[] = $mailbox->label;
            $report = $this->collect($mailbox, $deadline);
            $reports[] = $report;

            if ($report['failed'] === null) {
                $succeeded[$mailbox->label] = CarbonImmutable::now()->getTimestamp();
            }
        }

        $this->heartbeat->record(array_map(static fn (BounceMailbox $mailbox): string => $mailbox->label, $mailboxes), $succeeded, $attempted);

        return $reports;
    }

    /**
     * @return array{mailbox: string, handled: int, hard: int, soft: int, ignored: int, unrecognised: int, unattributed: int, duplicate: int, failed: ?string, duration_ms: int}
     */
    private function collect(BounceMailbox $mailbox, CarbonImmutable $deadline): array
    {
        $started = hrtime(true);
        /** @var array{handled: int, hard: int, soft: int, ignored: int, unrecognised: int, unattributed: int, duplicate: int} $counts */
        $counts = ['handled' => 0, 'hard' => 0, 'soft' => 0, 'ignored' => 0, 'unrecognised' => 0, 'unattributed' => 0, 'duplicate' => 0];
        $failed = null;
        $inbox = null;

        try {
            $inbox = $this->factory->open($mailbox);
            $inbox->ensureFolders(self::FOLDERS);

            foreach ($inbox->messages((int) config('messaging.bounces.per_run', 200)) as $message) {
                if (CarbonImmutable::now()->greaterThanOrEqualTo($deadline)) {
                    break;
                }

                $result = $this->handleMessage($inbox, $mailbox, $message);

                if ($result === null) {
                    continue;
                }

                $counts['handled']++;
                $counts[self::countKey($result)]++;
                app(Metrics::class)->increment('mail_bounce_messages_total', ['mailbox' => $mailbox->label, 'outcome' => $result->outcome->value]);
            }
        } catch (BounceInboxUnavailable $unavailable) {
            $failed = in_array($unavailable->reason, BounceInboxUnavailable::REASONS, true) ? $unavailable->reason : 'other';
        } catch (Throwable) {
            $failed = 'other';
        } finally {
            $inbox?->close();
        }

        if ($failed !== null) {
            app(Metrics::class)->increment('mail_bounce_collector_failures_total', ['mailbox' => $mailbox->label, 'reason' => $failed]);
            Log::warning('messaging.bounces.mailbox-failed', ['mailbox' => $mailbox->label, 'reason' => $failed]);
        }

        $report = [
            'mailbox' => $mailbox->label,
            'handled' => $counts['handled'],
            'hard' => $counts['hard'],
            'soft' => $counts['soft'],
            'ignored' => $counts['ignored'],
            'unrecognised' => $counts['unrecognised'],
            'unattributed' => $counts['unattributed'],
            'duplicate' => $counts['duplicate'],
            'failed' => $failed,
            'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
        ];

        Log::info('messaging.bounces.collected', $report);

        return $report;
    }

    /**
     * Null when the mail stays where it is. A `BounceInboxUnavailable` from
     * the inbox (fetch or move) ends the mailbox; anything else thrown for
     * this one mail ends only the mail (D27): a recording that failed is
     * retried next run, a mail the pipeline cannot read is filed under
     * `Unrecognised`. Both are counted and logged by class, never by content.
     */
    private function handleMessage(BounceInbox $inbox, BounceMailbox $mailbox, InboxMessage $message): ?ProcessedBounce
    {
        if ($message->size > (int) config('messaging.bounces.max_bytes')) {
            $inbox->move($message, BounceOutcome::UNRECOGNISED);

            return new ProcessedBounce(BounceOutcome::Oversized);
        }

        $raw = $inbox->raw($message);

        try {
            $result = $this->processor->process($raw, $mailbox->kind(), $message->internalDate);
        } catch (BounceEffectFailed $failure) {
            $cause = $failure->getPrevious() ?? $failure;

            // A recording that keeps failing must not hold its place at the
            // head of the queue for ever: past the age limit the mail is
            // filed for a human, like any other mail the pipeline cannot use.
            // The age is the server's internal date, else the bounce's own
            // Date header; a mail with neither cannot age, so it is filed now.
            $date = $message->internalDate ?? $failure->bounceDate;

            if ($date === null || $date->lessThan(CarbonImmutable::now()->subDays(self::RETRY_DAYS))) {
                return $this->quarantine($inbox, $mailbox, $message, $cause, 'messaging.bounces.aged-out', 'aged_out');
            }

            $this->mailFailed('messaging.bounces.effect-failed', $mailbox, $cause);

            return null;
        } catch (Throwable $failure) {
            return $this->quarantine($inbox, $mailbox, $message, $failure, 'messaging.bounces.mail-failed', 'other');
        }

        $inbox->move($message, $result->outcome->folder());

        return $result;
    }

    /** Files the mail under `Unrecognised`; it stays where it is when even that fails. */
    private function quarantine(BounceInbox $inbox, BounceMailbox $mailbox, InboxMessage $message, Throwable $failure, string $record, string $reason): ?ProcessedBounce
    {
        $this->mailFailed($record, $mailbox, $failure, $reason);

        try {
            $inbox->move($message, BounceOutcome::UNRECOGNISED);
        } catch (Throwable) {
            return null;
        }

        return new ProcessedBounce(BounceOutcome::Unrecognised);
    }

    private function mailFailed(string $record, BounceMailbox $mailbox, Throwable $failure, string $reason = 'other'): void
    {
        app(Metrics::class)->increment('mail_bounce_collector_failures_total', ['mailbox' => $mailbox->label, 'reason' => $reason]);
        Log::warning($record, ['mailbox' => $mailbox->label, 'exception' => $failure::class]);
    }

    /** The run log's count a result adds to; malformed and oversized count as unrecognised there. */
    private static function countKey(ProcessedBounce $result): string
    {
        return match ($result->outcome) {
            BounceOutcome::Recorded => $result->kind === BounceKind::Hard ? 'hard' : 'soft',
            BounceOutcome::Duplicate => 'duplicate',
            BounceOutcome::Ignored => 'ignored',
            BounceOutcome::Unattributed => 'unattributed',
            default => 'unrecognised',
        };
    }
}
