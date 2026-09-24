<?php

declare(strict_types=1);

namespace Konventix\Messaging\Listeners;

use Generator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\LazyCollection;
use Konventix\Content\Events\AnnouncementPublished;
use Konventix\Messaging\Actions\SendMessage;
use Konventix\Messaging\Announcements\AnnouncementPayloadFactory;
use Konventix\Messaging\Contracts\BrandAudience;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\Recipient;

/**
 * The intent-event exception (ADR-0041 point 8, D-CNT-08): Content
 * declares intent only — urgency and audience — and Messaging alone maps
 * that to channels and timing. Urgent bypasses digests and quiet hours;
 * a normal announcement coalesces per recipient through the
 * `content.announcements` topic's digest window.
 *
 * The audience is the announcing brand's own members, as Identity answers
 * `Contracts\BrandAudience` (#354): every active account with a membership
 * of the brand, each once — nobody from another brand, no locked,
 * anonymized or merged account. Both audience values mean that set:
 * `everyone` vs `logged-in` differs only for the public site, and Messaging
 * can only ever reach accounts.
 *
 * One wave per entry, ever: every send carries `correlation_key =
 * entry:<id>`, and before a chunk of members is sent to, the members that
 * already hold a row under that key are skipped — so a retried listener, a
 * replayed event or unpublish → publish mails nobody twice. A member with
 * no row in the recipient read model cannot be addressed (`SendMessage`
 * would throw); they are skipped with one warning per chunk instead of
 * aborting the wave (count plus the first 20 ids; `identity:replay-profiles`
 * fills the gap).
 *
 * Every send is `bulk`: the mail quota holds the wave, urgent or not, to
 * the bulk share of each window. The payload — title, link, and the full
 * text as paragraphs when the editor asked for it — is built once
 * (`AnnouncementPayloadFactory`, shared with the test send).
 *
 * Queued (on Messaging's own queue): publishing an entry must not wait on
 * a fan-out across a brand's whole membership. Two waves of one entry never
 * run at once (`WithoutOverlapping` on `announcement-wave:<entry id>`, a
 * cache lock): a second dispatch — publish, unpublish, publish in quick
 * succession on more than one worker — is released and, when it runs,
 * re-reads the log and sends nothing already sent. A wave that times out or
 * throws part-way is retried (`$tries`, `$backoff`), and the same
 * correlation-key read makes the retry resume where the wave stopped.
 */
final class SendAnnouncementNotifications implements ShouldQueue
{
    use InteractsWithQueue;

    private const int CHUNK = 500;

    private const int LOGGED_IDS = 20;

    public string $queue = 'messaging';

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(
        private readonly SendMessage $sendMessage,
        private readonly AnnouncementPayloadFactory $payloads,
        private readonly BrandAudience $audience,
    ) {}

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(AnnouncementPublished $event): array
    {
        return [(new WithoutOverlapping('announcement-wave:'.$event->entryId))->releaseAfter(30)->expireAfter(600)];
    }

    public function handle(AnnouncementPublished $event): void
    {
        $payload = $this->payloads->make($event->brandId, $event->slug, $event->title, $event->body);
        $key = 'entry:'.$event->entryId;

        // A generator over whatever iterable the binding answers — a list,
        // a generator or a LazyCollection — keeps the chunking lazy.
        $members = LazyCollection::make(
            /** @return Generator<int, string> */
            function () use ($event): Generator {
                foreach ($this->audience->memberIdsOf($event->brandId) as $id) {
                    yield $id;
                }
            },
        );

        foreach ($members->chunk(self::CHUNK) as $chunk) {
            $ids = $chunk->values()->all();

            $present = Recipient::query()->whereKey($ids)->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all();
            // No `brand_id` filter needed: entry ULIDs are globally unique.
            $done = MessageRecord::withoutBrandScope()
                ->where('correlation_key', $key)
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
    }
}
