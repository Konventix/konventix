<?php

declare(strict_types=1);

use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Konventix\Content\Actions\PublishEntry;
use Konventix\Content\Actions\PublishScheduledEntries;
use Konventix\Content\Enums\Permission;
use Konventix\Content\Enums\PublicationState;
use Konventix\Content\Events\AnnouncementPublished;
use Konventix\Content\Events\ContentEntryPublished;
use Konventix\Content\Models\ContentEntry;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;

use function Pest\Laravel\travelTo;

/**
 * Entries through the token API (#663): the console's list, editor and
 * lifecycle over the same Actions, and **publishing without mail unless the
 * call says `notify: true`** (operator decision of 2026-11-05). Helper names
 * are prefixed `contentApi` (.ai/rules/tests.md).
 */

/**
 * A token holding `$permissions` (every Content capability by default) and the
 * brand `sxlan` of its operator.
 *
 * @param  list<string>|null  $permissions
 * @return array{secret: string, brand: Brand, headers: array<string, string>}
 */
function contentApiWorld(?array $permissions = null): array
{
    $permissions ??= array_map(static fn (Permission $case): string => $case->value, Permission::cases());
    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);

    return ['secret' => $secret, 'brand' => $brand, 'headers' => apiHeaders($secret)];
}

function contentApiPath(string $tail = '', string $brand = 'sxlan'): string
{
    return apiUrl("brands/{$brand}/content/entries".($tail === '' ? '' : '/'.ltrim($tail, '/')));
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function contentApiBody(array $overrides = []): array
{
    return [
        'type' => 'announcement', 'title' => 'Doors open at noon', 'slug' => 'doors-open', 'audience' => 'everyone',
        'commentsEnabled' => false, 'urgency' => 'urgent', 'body' => "Bring cables.\n\nSee you there.", 'mailFullText' => true,
        ...$overrides,
    ];
}

/**
 * `content_entries` and the audit log as they stand, to prove a call left no trace.
 *
 * @return array{0: list<array<string, mixed>>, 1: int}
 */
function contentApiSnapshot(): array
{
    return [DB::table('content_entries')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(), DB::table('audit_log_entries')->count()];
}

/** @return list<object> the `content.*` audit entries so far, oldest first */
function contentApiAudited(): array
{
    return DB::table('audit_log_entries')->where('action', 'like', 'content.%')->orderBy('occurred_at')->orderBy('id')->get()->all();
}

/** The mail and in-app messages Messaging has produced: the proof that "no mail" means none. */
function contentApiMessages(): int
{
    test()->artisan('messaging:flush-held')->assertSuccessful();

    return MessageRecord::withoutBrandScope()->count() + InboxNotification::withoutBrandScope()->count() + count(Mail::mailer()->getSymfonyTransport()->messages());
}

it('lists entries without their text and reads one with it', function (): void {
    ['headers' => $headers, 'brand' => $brand] = contentApiWorld();
    $draft = ContentEntry::factory()->create(['title' => 'A draft', 'body' => 'Secret words']);
    ContentEntry::factory()->published()->create();

    $this->getJson(contentApiPath(), $headers)
        ->assertOk()->assertJsonPath('meta.count', 2)
        ->assertJsonMissingPath('data.0.body');
    $this->getJson(contentApiPath().'?state=draft&type=news', $headers)
        ->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.id', $draft->id)->assertJsonPath('data.0.state', 'draft');
    $this->getJson(contentApiPath().'?state=bogus', $headers)->assertStatus(422);

    $this->getJson(contentApiPath($draft->id), $headers)
        ->assertOk()->assertJsonPath('data.body', 'Secret words')->assertJsonPath('data.notifyOnPublish', true)
        ->assertJsonMissingPath('data.authorUserId');
    expect($brand->slug)->toBe('sxlan');
});

it('creates a draft with no author for a token, and audits the token', function (): void {
    ['headers' => $headers, 'brand' => $brand] = contentApiWorld();

    $this->postJson(contentApiPath(), contentApiBody(), $headers)
        ->assertCreated()->assertJsonPath('data.state', 'draft')->assertJsonPath('data.slug', 'doors-open')->assertJsonPath('data.publishedAt', null);

    $entry = ContentEntry::withoutBrandScope()->sole();
    expect($entry->brand_id)->toBe($brand->getKey())
        ->and($entry->author_user_id)->toBeNull()
        ->and($entry->state)->toBe(PublicationState::Draft);

    $audit = DB::table('audit_log_entries')->where('action', 'content.entry-created')->sole();
    expect($audit->subject_id)->toBe($entry->id)->and($audit->actor_type)->toBe('api_token')->and($audit->actor_user_id)->toBeNull()
        ->and(json_decode((string) $audit->context, true))->toBe(['type' => 'announcement', 'slug' => 'doors-open']);
});

it('answers a taken slug as a validation error and writes nothing', function (): void {
    ['headers' => $headers] = contentApiWorld();
    $this->postJson(contentApiPath(), contentApiBody(), $headers)->assertCreated();
    $other = ContentEntry::factory()->create(['slug' => 'other']);
    $before = contentApiSnapshot();

    $this->postJson(contentApiPath(), contentApiBody(['title' => 'Again']), $headers)
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('slug');
    $this->putJson(contentApiPath($other->id), contentApiBody(), $headers)->assertStatus(422)->assertJsonValidationErrors('slug');
    $this->postJson(contentApiPath(), contentApiBody(['slug' => 'Not A Slug', 'type' => 'poem']), $headers)->assertStatus(422)->assertJsonValidationErrors(['slug', 'type']);

    expect(contentApiSnapshot())->toBe($before);
});

it('replaces the content on update and leaves the state and the schedule alone', function (): void {
    ['headers' => $headers] = contentApiWorld();
    $entry = ContentEntry::factory()->published()->create(['title' => 'Old']);
    $moment = $entry->published_at->toIso8601String();

    $this->putJson(contentApiPath($entry->id), contentApiBody(['type' => 'news', 'title' => 'New', 'slug' => 'new-title']), $headers)
        ->assertOk()->assertJsonPath('data.title', 'New')->assertJsonPath('data.state', 'published')->assertJsonPath('data.publishedAt', $moment);

    expect($entry->refresh()->slug)->toBe('new-title')->and(array_column(contentApiAudited(), 'action'))->toBe(['content.entry-updated']);
});

it('publishes silently unless the call says notify true: nothing but an explicit true mails', function (array $body, bool $mails): void {
    Event::fake([AnnouncementPublished::class]);
    ['headers' => $headers] = contentApiWorld();
    $entry = ContentEntry::factory()->announcement()->create();

    $this->postJson(contentApiPath("{$entry->id}:publish"), $body, $headers)
        ->assertOk()->assertJsonPath('data.state', 'published')->assertJsonPath('data.notifyOnPublish', $mails);

    $mails ? Event::assertDispatched(AnnouncementPublished::class, 1) : Event::assertNotDispatched(AnnouncementPublished::class);
    expect($entry->refresh()->notify_on_publish)->toBe($mails);
})->with([
    'no body at all' => [[], false],
    'notify absent' => [['publishedAt' => null], false],
    'notify null' => [['notify' => null], false],
    'notify false' => [['notify' => false], false],
    'notify true' => [['notify' => true], true],
]);

it('refuses a notify that is not a boolean instead of guessing, and publishes nothing', function (mixed $notify): void {
    Event::fake([AnnouncementPublished::class, ContentEntryPublished::class]);
    ['headers' => $headers] = contentApiWorld();
    $entry = ContentEntry::factory()->announcement()->create();

    $this->postJson(contentApiPath("{$entry->id}:publish"), ['notify' => $notify], $headers)->assertStatus(422)->assertJsonValidationErrors('notify');

    expect($entry->refresh()->state)->toBe(PublicationState::Draft);
    Event::assertNotDispatched(AnnouncementPublished::class);
    Event::assertNotDispatched(ContentEntryPublished::class);
})->with(['the string true' => 'true', 'one' => 1, 'yes' => 'yes']);

it('sends no message at all when an announcement is published without notify, through the real wave', function (): void {
    ['headers' => $headers, 'brand' => $brand] = contentApiWorld();
    announcementWaveMember($brand->getKey(), 'one@example.test', 'en');
    announcementWaveMember($brand->getKey(), 'two@example.test', 'de');
    $id = $this->postJson(contentApiPath(), contentApiBody(), $headers)->assertCreated()->json('data.id');

    $this->postJson(contentApiPath("{$id}:publish"), [], $headers)->assertOk()->assertJsonPath('data.state', 'published');

    // Live and public, and the Messaging listener produced nothing.
    expect(ContentEntry::withoutBrandScope()->findOrFail($id)->isLive())->toBeTrue()
        ->and(contentApiMessages())->toBe(0);
});

it('mails the whole notification audience, once, when the call says notify true, through the real wave', function (): void {
    ['headers' => $headers, 'brand' => $brand] = contentApiWorld();
    announcementWaveMember($brand->getKey(), 'one@example.test', 'en');
    announcementWaveMember($brand->getKey(), 'two@example.test', 'de');
    $id = $this->postJson(contentApiPath(), contentApiBody(), $headers)->assertCreated()->json('data.id');

    $this->postJson(contentApiPath("{$id}:publish"), ['notify' => true], $headers)->assertOk();

    expect(contentApiMessages())->toBeGreaterThan(0)
        ->and(collect(Mail::mailer()->getSymfonyTransport()->messages())->map(fn ($sent): string => $sent->getOriginalMessage()->getTo()[0]->getAddress())->sort()->values()->all())
        ->toBe(['one@example.test', 'two@example.test'])
        ->and(MessageRecord::withoutBrandScope()->pluck('correlation_key')->unique()->all())->toBe(["entry:{$id}"]);
});

it('keeps a scheduled publication silent when the call had no notify, when it goes live', function (): void {
    ['headers' => $headers, 'brand' => $brand] = contentApiWorld();
    announcementWaveMember($brand->getKey(), 'one@example.test', 'en');
    $id = $this->postJson(contentApiPath(), contentApiBody(), $headers)->assertCreated()->json('data.id');
    $at = now()->addDay()->startOfSecond();

    $this->postJson(contentApiPath("{$id}:publish"), ['publishedAt' => $at->toIso8601String()], $headers)
        ->assertOk()->assertJsonPath('data.state', 'scheduled')->assertJsonPath('data.notifyOnPublish', false);
    expect(contentApiMessages())->toBe(0);

    travelTo($at->addMinute());
    $promoted = app(PublishScheduledEntries::class)->handle();

    expect($promoted)->toBe(1)
        ->and(ContentEntry::withoutBrandScope()->findOrFail($id)->state)->toBe(PublicationState::Published)
        ->and(contentApiMessages())->toBe(0);
});

it('mails when a scheduled publication that said notify true goes live, and not before', function (): void {
    ['headers' => $headers, 'brand' => $brand] = contentApiWorld();
    announcementWaveMember($brand->getKey(), 'one@example.test', 'en');
    $id = $this->postJson(contentApiPath(), contentApiBody(), $headers)->assertCreated()->json('data.id');
    $at = now()->addDay()->startOfSecond();

    $this->postJson(contentApiPath("{$id}:publish"), ['publishedAt' => $at->toIso8601String(), 'notify' => true], $headers)
        ->assertOk()->assertJsonPath('data.state', 'scheduled')->assertJsonPath('data.notifyOnPublish', true);
    expect(contentApiMessages())->toBe(0);

    travelTo($at->addMinute());
    app(PublishScheduledEntries::class)->handle();

    expect(contentApiMessages())->toBeGreaterThan(0);
});

it('stores a publish moment given with an offset in UTC and publishes now for none', function (): void {
    ['headers' => $headers] = contentApiWorld();
    $entry = ContentEntry::factory()->create();

    $this->postJson(contentApiPath("{$entry->id}:publish"), ['publishedAt' => '2099-06-08T22:00:00+02:00'], $headers)->assertOk()->assertJsonPath('data.state', 'scheduled');
    expect($entry->refresh()->published_at->utc()->toDateTimeString())->toBe('2099-06-08 20:00:00');

    $this->postJson(contentApiPath("{$entry->id}:publish"), ['publishedAt' => '2099-06-08 22:00'], $headers)->assertStatus(422)->assertJsonValidationErrors('publishedAt');
    $this->postJson(contentApiPath("{$entry->id}:publish"), ['publishedAt' => null], $headers)->assertOk()->assertJsonPath('data.state', 'published');
});

it('leaves the console as it was: it notifies unless "Notify" is unticked', function (): void {
    Event::fake([AnnouncementPublished::class, ContentEntryPublished::class]);
    $brand = $this->withBrand();
    [, $admin] = contentConsoleOperator($brand);
    $default = ContentEntry::factory()->announcement()->create();
    $unticked = ContentEntry::factory()->announcement()->create();

    // The Action's own default, and the console's, are both still "notify".
    $this->actingAs($admin)->post("http://admin.contentauth.test/admin/content/{$default->id}/publish")->assertRedirect();
    Event::assertDispatched(AnnouncementPublished::class, 1);
    expect($default->refresh()->notify_on_publish)->toBeTrue();

    $this->actingAs($admin)->post("http://admin.contentauth.test/admin/content/{$unticked->id}/publish", ['notify' => false])->assertRedirect();
    Event::assertDispatched(AnnouncementPublished::class, 1);
    expect($unticked->refresh()->notify_on_publish)->toBeFalse();

    $this->withBrand($brand);
    $direct = ContentEntry::factory()->announcement()->create();
    app(PublishEntry::class)->handle($direct);
    Event::assertDispatched(AnnouncementPublished::class, 2);
});

it('unpublishes, also a scheduled entry, and archives', function (): void {
    ['headers' => $headers] = contentApiWorld();
    $live = ContentEntry::factory()->published()->create();
    $scheduled = ContentEntry::factory()->create();
    app(PublishEntry::class)->handle($scheduled, now()->addWeek(), false);

    $this->postJson(contentApiPath("{$live->id}:unpublish"), [], $headers)->assertOk()->assertJsonPath('data.state', 'unpublished');
    $this->postJson(contentApiPath("{$scheduled->id}:unpublish"), [], $headers)->assertOk()->assertJsonPath('data.state', 'unpublished');
    $this->postJson(contentApiPath("{$live->id}:archive"), [], $headers)->assertOk()->assertJsonPath('data.state', 'archived');
    // Repeating is harmless and records nothing a second time.
    $this->postJson(contentApiPath("{$live->id}:archive"), [], $headers)->assertOk();

    expect(array_column(contentApiAudited(), 'action'))->toBe(['content.entry-scheduled', 'content.entry-unpublished', 'content.entry-unpublished', 'content.entry-archived']);
});

it('audits every write with the token, and the notify choice on publishing', function (): void {
    ['headers' => $headers] = contentApiWorld();
    $id = $this->postJson(contentApiPath(), contentApiBody(), $headers)->assertCreated()->json('data.id');
    $this->putJson(contentApiPath($id), contentApiBody(['title' => 'Changed']), $headers)->assertOk();
    $this->postJson(contentApiPath("{$id}:publish"), [], $headers)->assertOk();
    $other = $this->postJson(contentApiPath(), contentApiBody(['slug' => 'later']), $headers)->json('data.id');
    $this->postJson(contentApiPath("{$other}:publish"), ['notify' => true, 'publishedAt' => '2099-01-01T10:00:00Z'], $headers)->assertOk();

    $entries = collect(contentApiAudited());
    expect($entries->pluck('action')->all())->toBe(['content.entry-created', 'content.entry-updated', 'content.entry-published', 'content.entry-created', 'content.entry-scheduled'])
        ->and($entries->pluck('actor_type')->unique()->all())->toBe(['api_token'])
        ->and($entries->pluck('actor_user_id')->filter()->all())->toBe([]);

    $published = json_decode((string) $entries[2]->context, true);
    $scheduled = json_decode((string) $entries[4]->context, true);
    // Silent: asked for no mail, and none announced. Scheduled with notify: asked, not yet announced.
    expect($published)->toMatchArray(['notify' => false, 'announced' => false, 'slug' => 'doors-open'])
        ->and($scheduled)->toMatchArray(['notify' => true, 'slug' => 'later'])
        // No text in the trail, only type and slug.
        ->and(json_encode($entries->pluck('context')->all()))->not->toContain('Changed')->not->toContain('Bring cables');
});

it('audits the promotion of a scheduled entry with the choice it kept', function (): void {
    ['headers' => $headers] = contentApiWorld();
    $id = $this->postJson(contentApiPath(), contentApiBody(), $headers)->json('data.id');
    $at = now()->addHour()->startOfSecond();
    $this->postJson(contentApiPath("{$id}:publish"), ['publishedAt' => $at->toIso8601String()], $headers)->assertOk();

    travelTo($at->addMinute());
    app(PublishScheduledEntries::class)->handle();

    $promoted = collect(contentApiAudited())->last();
    expect($promoted->action)->toBe('content.entry-published')
        ->and(json_decode((string) $promoted->context, true))->toMatchArray(['notify' => false, 'announced' => false]);
});

it('refuses every write without its capability and writes nothing', function (): void {
    ['headers' => $readOnly] = contentApiWorld([Permission::ViewEntries->value]);
    $entry = ContentEntry::factory()->announcement()->create();
    $before = contentApiSnapshot();

    $this->getJson(contentApiPath(), $readOnly)->assertOk();
    $this->getJson(contentApiPath($entry->id), $readOnly)->assertOk();
    $this->postJson(contentApiPath(), contentApiBody(), $readOnly)->assertForbidden()->assertJsonPath('code', 'forbidden');
    $this->putJson(contentApiPath($entry->id), contentApiBody(), $readOnly)->assertForbidden();
    foreach (['publish', 'unpublish', 'archive'] as $verb) {
        $this->postJson(contentApiPath("{$entry->id}:{$verb}"), ['notify' => true], $readOnly)->assertForbidden();
    }

    expect(contentApiSnapshot())->toBe($before);
});

it('keeps authoring and publishing apart: an author who may not publish cannot', function (): void {
    ['headers' => $author] = contentApiWorld([Permission::ViewEntries->value, Permission::ManageEntries->value]);

    $id = $this->postJson(contentApiPath(), contentApiBody(), $author)->assertCreated()->json('data.id');
    $this->putJson(contentApiPath($id), contentApiBody(['title' => 'Edited']), $author)->assertOk();
    $before = contentApiSnapshot();

    foreach (['publish', 'unpublish', 'archive'] as $verb) {
        $this->postJson(contentApiPath("{$id}:{$verb}"), ['notify' => true], $author)->assertForbidden();
    }
    expect(contentApiSnapshot())->toBe($before);

});

it('does not let a token that may only publish read or write entries', function (): void {
    ['headers' => $publisher] = contentApiWorld([Permission::PublishEntries->value]);
    $entry = ContentEntry::factory()->create();
    $before = contentApiSnapshot();

    $this->getJson(contentApiPath(), $publisher)->assertForbidden();
    $this->postJson(contentApiPath(), contentApiBody(), $publisher)->assertForbidden();
    $this->putJson(contentApiPath($entry->id), contentApiBody(), $publisher)->assertForbidden();

    expect(contentApiSnapshot())->toBe($before);
});

it('reads and writes nothing for a token without a role at all', function (): void {
    ['headers' => $none] = contentApiWorld(['platform.view-brands']);
    $before = contentApiSnapshot();

    $this->getJson(contentApiPath(), $none)->assertForbidden();
    $this->postJson(contentApiPath(), contentApiBody(), $none)->assertForbidden();

    expect(contentApiSnapshot())->toBe($before);
});

it('asks the module gate, which always answers yes for the core module Content', function (): void {
    // Content is not gateable (ContentServiceProvider), so there is no switch to turn off; the
    // endpoint still asks, which this pins so it stays right should that ever change.
    expect(app(ModuleGate::class)->isGateable('content'))->toBeFalse();

    $gate = Mockery::mock(ModuleGate::class)->makePartial();
    $gate->shouldReceive('isActiveForBrand')->with('content', Mockery::type('string'))->once()->andReturn(false);
    app()->instance(ModuleGate::class, $gate);
    ['headers' => $headers] = contentApiWorld();

    $this->getJson(contentApiPath(), $headers)->assertForbidden();
});

it('does not reach another brand\'s entry, whatever the call', function (): void {
    ['headers' => $headers, 'brand' => $brand] = contentApiWorld();
    $mine = ContentEntry::factory()->announcement()->create(['slug' => 'mine']);
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->set($other);
    $theirs = ContentEntry::factory()->announcement()->create(['slug' => 'theirs', 'title' => 'Not yours']);
    app(BrandContext::class)->set($brand);
    $before = contentApiSnapshot();

    $this->getJson(contentApiPath($theirs->id), $headers)->assertNotFound();
    $this->putJson(contentApiPath($theirs->id), contentApiBody(), $headers)->assertNotFound();
    foreach (['publish', 'unpublish', 'archive'] as $verb) {
        $this->postJson(contentApiPath("{$theirs->id}:{$verb}"), ['notify' => true], $headers)->assertNotFound();
    }
    $this->getJson(contentApiPath(), $headers)->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.id', $mine->id);
    $this->getJson(contentApiPath('', 'nowhere'), $headers)->assertNotFound();
    // The same slug is free in this brand: slugs are unique per brand.
    $this->postJson(contentApiPath(), contentApiBody(['slug' => 'theirs']), $headers)->assertCreated();

    expect(ContentEntry::withoutBrandScope()->whereKey($theirs->id)->value('state'))->toBe(PublicationState::Draft)
        ->and(contentApiSnapshot()[0])->not->toBe($before[0]);
    // Theirs is untouched, reachable under their own brand.
    $this->getJson(contentApiPath($theirs->id, 'other'), $headers)->assertOk()->assertJsonPath('data.title', 'Not yours');
});

it('leaves the database, the audit log and the queue untouched on a dry run of every write', function (): void {
    ['headers' => $headers] = contentApiWorld();
    $draft = ContentEntry::factory()->announcement()->create();
    $live = ContentEntry::factory()->published()->create();
    Queue::fake();
    Event::fake([AnnouncementPublished::class, ContentEntryPublished::class]);
    $before = contentApiSnapshot();

    $this->postJson(contentApiPath().'?dryRun=true', contentApiBody(['slug' => 'dry']), $headers)->assertCreated()->assertHeader('Konventix-Dry-Run', 'true');
    $this->putJson(contentApiPath($draft->id).'?dryRun=true', contentApiBody(['slug' => 'dry-edit']), $headers)->assertOk()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.slug', 'dry-edit');
    $this->postJson(contentApiPath("{$draft->id}:publish").'?dryRun=true', ['notify' => true], $headers)->assertOk()->assertJsonPath('data.state', 'published');
    $this->postJson(contentApiPath("{$draft->id}:publish"), ['notify' => true, 'dryRun' => true, 'publishedAt' => '2099-01-01T10:00:00Z'], $headers)->assertOk()->assertJsonPath('data.state', 'scheduled');
    $this->postJson(contentApiPath("{$live->id}:unpublish").'?dryRun=true', [], $headers)->assertOk()->assertJsonPath('data.state', 'unpublished');
    $this->postJson(contentApiPath("{$live->id}:archive").'?dryRun=true', [], $headers)->assertOk()->assertJsonPath('data.state', 'archived');

    expect(contentApiSnapshot())->toBe($before);
    Event::assertNotDispatched(AnnouncementPublished::class);
    Event::assertNotDispatched(ContentEntryPublished::class);
    Queue::assertNothingPushed();
});

it('sends nothing and queues nothing on a dry run with notify true, and a real one would have', function (): void {
    ['headers' => $headers, 'brand' => $brand] = contentApiWorld();
    announcementWaveMember($brand->getKey(), 'one@example.test', 'en');
    $entry = ContentEntry::factory()->announcement()->create();

    // The real listeners, not a fake event: nothing reaches Messaging.
    $this->postJson(contentApiPath("{$entry->id}:publish").'?dryRun=true', ['notify' => true], $headers)->assertOk()->assertHeader('Konventix-Dry-Run', 'true');
    expect($entry->refresh()->state)->toBe(PublicationState::Draft)->and(contentApiMessages())->toBe(0);

    // The control: with the queue faked, the same call without dryRun does enqueue the wave.
    Queue::fake();
    $this->postJson(contentApiPath("{$entry->id}:publish"), ['notify' => true], $headers)->assertOk();
    Queue::assertPushed(CallQueuedListener::class, fn (CallQueuedListener $job): bool => str_contains($job->class, 'SendAnnouncementNotifications'));
});
