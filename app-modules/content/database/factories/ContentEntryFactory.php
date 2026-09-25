<?php

declare(strict_types=1);

namespace Konventix\Content\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Content\Enums\Audience;
use Konventix\Content\Enums\ContentType;
use Konventix\Content\Enums\NotificationAudience;
use Konventix\Content\Enums\PublicationState;
use Konventix\Content\Enums\Urgency;
use Konventix\Content\Models\ContentEntry;

/**
 * @extends Factory<ContentEntry>
 */
class ContentEntryFactory extends Factory
{
    /** @var class-string<ContentEntry> */
    protected $model = ContentEntry::class;

    /**
     * Draft by default: publishing is an act with events attached, so a
     * factory that published implicitly would make every test emit them.
     *
     * No `brand_id` here on purpose: BelongsToBrand stamps it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $title = fake()->sentence(4);

        return [
            'event_id' => null,
            'author_user_id' => (string) Str::ulid(),
            'type' => ContentType::News,
            'slug' => Str::slug($title).'-'.Str::lower(Str::random(5)),
            'title' => $title,
            'teaser' => fake()->sentence(),
            'body' => fake()->paragraphs(2, true),
            'state' => PublicationState::Draft,
            'audience' => Audience::Everyone,
            'urgency' => null,
            'published_at' => null,
            'comments_enabled' => false,
            'mail_full_text' => false,
            'notification_audience' => NotificationAudience::Members,
        ];
    }

    public function published(): static
    {
        return $this->state(fn (array $attributes): array => [
            'state' => PublicationState::Published,
            'published_at' => now()->subHour(),
        ]);
    }

    public function announcement(Urgency $urgency = Urgency::Normal): static
    {
        return $this->state(fn (array $attributes): array => [
            'type' => ContentType::Announcement,
            'urgency' => $urgency,
        ]);
    }

    /**
     * The editor's full-text switch (#354). Announcement-only — combine with
     * `announcement()`; on any other type `CreateEntry`/`UpdateEntry` would
     * never store it.
     */
    public function mailFullText(): static
    {
        return $this->state(fn (array $attributes): array => ['mail_full_text' => true]);
    }

    /**
     * Whom the announcement's notification is for (#25, #102).
     * Announcement-only — combine with `announcement()`; for the event-based
     * values set `event_id` in `create([...])`, which the editor insists on.
     */
    public function notificationAudience(NotificationAudience $audience): static
    {
        return $this->state(fn (array $attributes): array => ['notification_audience' => $audience]);
    }

    public function withComments(): static
    {
        return $this->state(fn (array $attributes): array => ['comments_enabled' => true]);
    }

    public function loggedInOnly(): static
    {
        return $this->state(fn (array $attributes): array => ['audience' => Audience::LoggedIn]);
    }
}
