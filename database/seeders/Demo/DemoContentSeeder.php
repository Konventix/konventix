<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Content\Actions\CreateEntry;
use Konventix\Content\Actions\PublishEntry;
use Konventix\Content\Data\ContentEntryData;
use Konventix\Content\Enums\Audience;
use Konventix\Content\Enums\ContentType;
use Konventix\Content\Enums\Urgency;
use Konventix\Content\Models\ContentEntry;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\Interactions\PostComment;
use Konventix\Platform\Actions\Interactions\RemoveComment;
use Konventix\Platform\Actions\Interactions\ReportComment;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Interactions\Subjects;
use Konventix\Platform\Models\Brand;

/**
 * The newsroom: a published article with a live comment thread, a
 * logged-in-only post, a draft nobody has released, and an urgent
 * announcement.
 *
 * The announcement is not decoration. Publishing one emits
 * `AnnouncementPublished`, which Messaging turns into a per-recipient
 * fan-out across the channels each account has left enabled (ADR-0041) —
 * so this is also what puts real rows in the delivery log and the
 * notification bell.
 *
 * Comments land in every state the moderation queue distinguishes:
 * visible, removed by a moderator, and one that a reader has reported.
 *
 * Idempotent per slug.
 */
final class DemoContentSeeder
{
    public function __construct(
        private readonly ActionDispatcher $dispatcher,
        private readonly PostComment $postComment,
        private readonly RemoveComment $removeComment,
        private readonly ReportComment $reportComment,
        private readonly Subjects $subjects,
    ) {}

    /**
     * @param  Collection<int, User>  $members
     */
    public function handle(Brand $brand, ?Event $event, Collection $members, EventArchetype $archetype): void
    {
        $author = $members->first();

        if ($author === null) {
            return;
        }

        $leadStory = $archetype->leadStory($brand->name);

        $lineup = $this->seedEntry(
            $brand,
            $author,
            type: ContentType::News,
            title: $leadStory['title'],
            teaser: $leadStory['teaser'],
            eventId: $event?->getKey(),
            commentsEnabled: true,
            publish: true,
        );

        $this->seedEntry(
            $brand,
            $author,
            type: ContentType::News,
            title: 'Crew briefing and shift handover',
            teaser: 'Everything the team needs before doors open.',
            eventId: $event?->getKey(),
            audience: Audience::LoggedIn,
            publish: true,
        );

        $this->seedEntry(
            $brand,
            $author,
            type: ContentType::News,
            title: 'After-show report (draft)',
            teaser: 'Numbers, photos and thank-yous. Not finished.',
            eventId: $event?->getKey(),
            publish: false,
        );

        $this->seedEntry(
            $brand,
            $author,
            type: ContentType::Announcement,
            title: 'Hall B doors open one hour later',
            teaser: 'A delivery is blocking the loading bay until 11:00.',
            eventId: $event?->getKey(),
            urgency: Urgency::Urgent,
            publish: true,
        );

        $this->seedComments($lineup, $members, $author);
    }

    private function seedEntry(
        Brand $brand,
        User $author,
        ContentType $type,
        string $title,
        string $teaser,
        ?string $eventId,
        bool $publish,
        Audience $audience = Audience::Everyone,
        ?Urgency $urgency = null,
        bool $commentsEnabled = false,
    ): ContentEntry {
        $slug = Str::slug($brand->slug.'-'.$title);

        $existing = ContentEntry::query()->firstWhere('slug', $slug);

        if ($existing !== null) {
            return $existing;
        }

        $entry = $this->system()->dispatch(
            CreateEntry::class,
            $brand->getKey(),
            new ContentEntryData(
                type: $type,
                title: $title,
                slug: $slug,
                audience: $audience,
                commentsEnabled: $commentsEnabled,
                teaser: $teaser,
                body: fake()->text(800),
                urgency: $urgency,
                eventId: $eventId,
            ),
            $author->getKey(),
        );

        // Publication is a separate act, never a side effect of creation:
        // it emits, and for an announcement it notifies.
        return $publish ? $this->system()->dispatch(PublishEntry::class, $entry) : $entry;
    }

    /**
     * The converted Actions authorize (ADR-0015): the seed writes as a named
     * system actor, which passes the row rule and shows in the audit trail.
     */
    private function system(): ActionDispatcher
    {
        return $this->dispatcher->as(Actor::system('content:demo-seed'));
    }

    /**
     * @param  Collection<int, User>  $members
     */
    private function seedComments(ContentEntry $entry, Collection $members, User $moderator): void
    {
        if (DB::table('interaction_comments')->where('module', 'content')->where('subject_id', $entry->getKey())->exists()) {
            return;
        }

        $commenters = $members->take(4)->values();

        if ($commenters->isEmpty()) {
            return;
        }

        $subject = $this->subjects->forModeration('content', 'entry', $entry->getKey(), $entry->brand_id);

        if ($subject === null) {
            return;
        }

        $bodies = [
            'Finally. Booking the train now.',
            'Is the hall accessible from the north entrance?',
            'BUY CHEAP TICKETS AT example.invalid',
            'Last year was great, looking forward to it.',
        ];

        $commenters->each(function (User $user, int $index) use ($subject, $bodies, $moderator, $members): void {
            $comment = $this->postComment->handle($subject, $user, $bodies[$index] ?? fake()->sentence());

            if ($index === 2) {
                // The spam one is removed, which is what the queue is for.
                $this->removeComment->handle($comment, (string) $moderator->getKey());

                return;
            }

            // One visible comment carries a reader report, filed by another member.
            if ($index === 1) {
                $reporter = $members->first(fn (User $member): bool => $member->getKey() !== $user->getKey());

                if ($reporter !== null) {
                    $this->reportComment->handle($comment, $subject, $reporter, ReportReason::Spam, null);
                }
            }
        });
    }
}
