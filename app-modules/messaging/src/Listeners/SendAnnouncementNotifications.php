<?php

declare(strict_types=1);

namespace Konventix\Messaging\Listeners;

use DateTimeInterface;
use Generator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\LazyCollection;
use Konventix\Content\Events\AnnouncementPublished;
use Konventix\Messaging\Announcements\AnnouncementPayloadFactory;
use Konventix\Messaging\Contracts\AdmittedAudience;
use Konventix\Messaging\Contracts\BrandAudience;
use Konventix\Messaging\Contracts\RegisteredAudience;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\Recipient;
use Konventix\Messaging\Sending\SendMessage;
use ReflectionProperty;

/**
 * The intent-event exception (ADR-0041 point 8, D-CNT-08): Content
 * declares intent only — urgency and audience — and Messaging alone maps
 * that to channels and timing. Urgent bypasses digests and quiet hours;
 * a normal announcement coalesces per recipient through the
 * `content.announcements` topic's digest window.
 *
 * The notification audience (`AnnouncementPublished::$notificationAudience`,
 * #102) picks the set: `members` from Identity's `Contracts\BrandAudience`
 * (#354), `registered` from Registration's `Contracts\RegisteredAudience`
 * (confirmed registrants), `admitted` from Admission's
 * `Contracts\AdmittedAudience` (assigned ticket holders) — the last two
 * relative to the entry's event, and each id list narrowed chunk by chunk by
 * Identity (`BrandAudience::activeMembersAmong()`) to the brand's active
 * members, so nobody from another brand and no locked, anonymized or merged
 * account is reached; an event-based wave that ends up reaching nobody logs
 * a warning. The editor refuses an event-based audience without an event;
 * should one arrive anyway (a replayed or hand-built event), the wave falls
 * back to all members with a warning — a defensive net, since no
 * brand-level "active event" exists to stand in for it. Page visibility (`audience`: `everyone` vs
 * `logged-in`) plays no part — it differs only for the public site, and
 * Messaging can only ever reach accounts.
 *
 * One wave per entry, ever: every send carries `correlation_key =
 * entry:<id>`, and before a chunk of members is sent to, the members that
 * already hold a mail row under that key are skipped — so a retried
 * listener, a replayed event or unpublish → publish mails nobody twice.
 * Only the mail row counts: `SendMessage` writes the in-app row before the
 * mail row, and a worker killed between the two must not cost the member
 * the mail. Such a member sees the in-app notice twice after the retry —
 * the cheaper of the two mistakes. The key stays per entry whatever the
 * audience, so changing the audience and then unpublish → publish reaches
 * only the people not notified yet. A member with
 * no row in the recipient read model cannot be addressed (`SendMessage`
 * would throw); they are skipped with one warning per chunk instead of
 * aborting the wave (count plus the first 20 ids; `identity:replay-profiles`
 * fills the gap).
 *
 * Every send is `bulk`: its mail is written held and the every-minute
 * flush releases the wave, urgent or not, within the bulk share of each
 * window (`SendMessage` says why not at accept time). The payload — title,
 * link, and the full text as paragraphs when the editor asked for it — is
 * built once (`AnnouncementPayloadFactory`, shared with the test send).
 *
 * Queued (on Messaging's own queue): publishing an entry must not wait on
 * a fan-out across a brand's whole membership. Two waves of one entry never
 * run at once (`WithoutOverlapping` on `announcement-wave:<entry id>`, a
 * cache lock): a second dispatch — publish, unpublish, publish in quick
 * succession on more than one worker — is released and, when it runs,
 * re-reads the log and sends nothing already sent.
 *
 * Retries are bounded by time, not by count (`retryUntil()`, 30 minutes):
 * every release by the lock counts as an attempt, so a `$tries` budget would
 * be burnt by a duplicate waiting behind a long wave, or by a wave finding
 * its own orphaned lock. The lock's expiry is tied to one attempt's
 * lifetime — at least the messaging supervisor's 75 s timeout, at most the
 * queue's `retry_after` of 90 s — because a timed-out worker is killed
 * before the middleware releases the lock. A timed-out wave is therefore
 * re-delivered by the queue after `retry_after` (~90 s, not the backoff),
 * finds the lock expired, and resumes where it stopped: the correlation-key
 * read skips everyone already sent to, so a wave that needs more than 75 s
 * per attempt converges over attempts. `$backoff` spaces the retries after a
 * thrown exception. A duplicate waits at most the same 30 minutes behind a
 * running wave, then fails without mailing anyone.
 */
final class SendAnnouncementNotifications implements ShouldQueue
{
    use InteractsWithQueue;

    private const int CHUNK = 500;

    private const int LOGGED_IDS = 20;

    public string $queue = 'messaging';

    /**
     * Push the job only once the publishing transaction has committed, like
     * every other queued listener: `after_commit` is false on the queues, so
     * without this a wave dispatched from inside a transaction could start
     * before the entry it announces is visible, or outlive a rollback.
     * `PublishEntry` already fires the event after commit; this keeps any
     * other dispatcher safe too.
     */
    public bool $afterCommit = true;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(
        private readonly SendMessage $sendMessage,
        private readonly AnnouncementPayloadFactory $payloads,
        private readonly BrandAudience $audience,
        private readonly RegisteredAudience $registered,
        private readonly AdmittedAudience $admitted,
    ) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(30);
    }

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(AnnouncementPublished $event): array
    {
        return [(new WithoutOverlapping('announcement-wave:'.$event->entryId))->releaseAfter(30)->expireAfter(90)];
    }

    public function handle(AnnouncementPublished $event): void
    {
        $payload = $this->payloads->make($event->brandId, $event->slug, $event->title, $event->body);
        $key = 'entry:'.$event->entryId;

        [$source, $narrow] = $this->recipientsOf($event);
        // A generator over whatever iterable the binding answers — a list,
        // a generator or a LazyCollection — keeps the chunking lazy.
        $members = LazyCollection::make(
            /** @return Generator<int, string> */
            function () use ($source): Generator {
                foreach ($source as $id) {
                    yield $id;
                }
            },
        );

        $reached = 0;

        foreach ($members->chunk(self::CHUNK) as $chunk) {
            $ids = array_values($chunk->all());

            if ($narrow) {
                $ids = $this->audience->activeMembersAmong($event->brandId, $ids);
                $reached += count($ids);

                if ($ids === []) {
                    continue;
                }
            }

            $present = Recipient::query()->whereKey($ids)->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all();
            // No `brand_id` filter needed: entry ULIDs are globally unique.
            $done = MessageRecord::withoutBrandScope()
                ->where('correlation_key', $key)
                ->where('channel', Channel::Mail)
                ->whereIn('recipient_id', $ids)
                ->distinct()
                ->pluck('recipient_id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all();

            $missing = array_values(array_diff($ids, $present));

            if ($missing !== []) {
                Log::warning('Announcement member has no recipient projection; skipped.', [
                    'entry_id' => $event->entryId,
                    'brand_id' => $event->brandId,
                    'count' => count($missing),
                    'user_ids' => array_slice($missing, 0, self::LOGGED_IDS),
                ]);
            }

            foreach (array_diff($ids, $missing, $done) as $recipientId) {
                $this->sendMessage->handle(new SendMessageRequest(
                    recipientId: $recipientId,
                    templateKey: 'messaging.announcement',
                    payload: $payload,
                    brandId: $event->brandId,
                    topicKey: 'content.announcements',
                    urgent: $event->urgency === 'urgent',
                    correlationKey: $key,
                    bulk: true,
                ));
            }
        }

        // A typo'd or foreign event id, or an event nobody is confirmed for
        // or holds a ticket of, answers an empty set — say so rather than
        // finish silently (the editor cannot check the id yet).
        if ($narrow && $reached === 0) {
            Log::warning('Announcement audience is empty; nobody notified.', [
                'entry_id' => $event->entryId,
                'brand_id' => $event->brandId,
                'audience' => self::audienceOf($event),
                'event_id' => $event->eventId,
            ]);
        }
    }

    /**
     * The id source for the event's notification audience, and whether its
     * ids still have to be narrowed to the brand's active members.
     *
     * @return array{iterable<string>, bool}
     */
    private function recipientsOf(AnnouncementPublished $event): array
    {
        $audience = self::audienceOf($event);
        $context = [
            'entry_id' => $event->entryId,
            'brand_id' => $event->brandId,
            'audience' => $audience,
        ];

        if (! in_array($audience, ['members', 'registered', 'admitted'], true)) {
            Log::warning('Unknown announcement audience; notifying all members instead.', $context);
        } elseif ($audience !== 'members' && $event->eventId === null) {
            Log::warning('Announcement audience needs an event; notifying all members instead.', $context);
        }

        return match (true) {
            $audience === 'registered' && $event->eventId !== null => [$this->registered->registeredIdsOf($event->brandId, $event->eventId), true],
            $audience === 'admitted' && $event->eventId !== null => [$this->admitted->admittedIdsOf($event->brandId, $event->eventId), true],
            default => [$this->audience->memberIdsOf($event->brandId), false],
        };
    }

    /**
     * A job queued before #102 unserialises without the property, and
     * reading an uninitialised typed property throws; `??`/`isset` on a
     * non-nullable promoted property would be flagged by PHPStan. Such a
     * wave meant all members.
     */
    private static function audienceOf(AnnouncementPublished $event): string
    {
        return (new ReflectionProperty($event, 'notificationAudience'))->isInitialized($event)
            ? $event->notificationAudience
            : 'members';
    }
}
