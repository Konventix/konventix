<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\NotificationPreference;
use Konventix\Messaging\Topics\Topic;
use Konventix\Platform\Actions\Interactions\ApproveComment;
use Konventix\Platform\Actions\Interactions\HideComment;
use Konventix\Platform\Actions\Interactions\PostComment;
use Konventix\Platform\Actions\Interactions\RemoveComment;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Events\CommentPosted;
use Konventix\Platform\Interactions\Subject;
use Konventix\Platform\Interactions\SubjectTypeRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandDomain;
use Konventix\Platform\Models\InteractionComment;

/**
 * #413: the author of a comment hears about a reply — in-app by default, by
 * mail only if they ask — once per reply, never about their own, and never
 * about a reply nobody may read.
 */
function replyNoticeMember(string $brandId): User
{
    $user = User::factory()->create();

    event(new UserRegistered(
        userId: (string) $user->getKey(),
        brandId: $brandId,
        email: $user->email,
        displayName: $user->name,
        username: $user->username,
        locale: 'en',
        registeredAt: now()->toIso8601String(),
    ));

    return $user;
}

/**
 * @return array{0: string, 1: Subject, 2: User, 3: User, 4: InteractionComment}
 */
function replyNoticeScene(Brand $brand, CommentMode $mode = CommentMode::Open): array
{
    $brandId = (string) $brand->getKey();
    $subject = interactionsSubject((string) Str::ulid(), $mode);
    $rootAuthor = replyNoticeMember($brandId);
    $replier = replyNoticeMember($brandId);
    $root = app(PostComment::class)->handle($subject, $rootAuthor, 'The root');
    // A premoderated root waits too; approve it so replies have a visible root.
    if ($root->state->value === 'pending') {
        app(ApproveComment::class)->handle($root, (string) User::factory()->create()->getKey());
    }

    return [$brandId, $subject, $rootAuthor, $replier, $root->refresh()];
}

it('notifies the root comment\'s author in-app, once, with the replier, subject, excerpt and a link', function (): void {
    [, $subject, $rootAuthor, $replier, $root] = replyNoticeScene($this->withBrand());

    $reply = app(PostComment::class)->handle($subject, $replier, 'You are right about that', $root);

    $row = InboxNotification::withoutBrandScope()->where('recipient_id', (string) $rootAuthor->getKey())->sole();
    expect($row->topic_key)->toBe('interactions.replies')
        ->and($row->title)->toContain($replier->username)
        ->and($row->body)->toContain('You are right about that')
        ->and($row->body)->toContain($subject->describe()->label)
        ->and($row->url)->toEndWith($subject->describe()->url.'#comment-'.$reply->id);

    // The mail channel is available but off by default.
    expect(MessageRecord::withoutBrandScope()->where('channel', 'mail')->count())->toBe(0);
});

it('does not notify the author about their own reply, or when the preference is off', function (): void {
    [, $subject, $rootAuthor, $replier, $root] = replyNoticeScene($this->withBrand());

    app(PostComment::class)->handle($subject, $rootAuthor, 'Replying to myself', $root);
    expect(InboxNotification::withoutBrandScope()->count())->toBe(0);

    NotificationPreference::query()->create([
        'recipient_id' => (string) $rootAuthor->getKey(),
        'topic_key' => 'interactions.replies',
        'channel' => 'in_app',
        'enabled' => false,
    ]);
    app(PostComment::class)->handle($subject, $replier, 'A reply they opted out of', $root);

    expect(InboxNotification::withoutBrandScope()->count())->toBe(0);
});

it('notifies once per reply across posting and approval, and when a hidden reply is restored', function (): void {
    [$brandId, $subject, $rootAuthor, $replier] = replyNoticeScene($this->withBrand(), CommentMode::Premoderated);
    $moderator = (string) User::factory()->create()->getKey();
    $root = app(PostComment::class)->handle($subject, replyNoticeMember($brandId), 'Waiting root');
    app(ApproveComment::class)->handle($root, $moderator);
    $rootOwner = $root->author_user_id;

    $reply = app(PostComment::class)->handle($subject, $replier, 'Waiting for approval', $root->refresh());
    expect(InboxNotification::withoutBrandScope()->where('recipient_id', $rootOwner)->count())->toBe(0);

    app(ApproveComment::class)->handle($reply, $moderator);
    expect(InboxNotification::withoutBrandScope()->where('recipient_id', $rootOwner)->count())->toBe(1);

    // Hide and restore: became visible again, same reply, same single notice.
    app(HideComment::class)->handle($reply->refresh(), $moderator);
    app(ApproveComment::class)->handle($reply->refresh(), $moderator);
    CommentPosted::dispatch($reply->id, $brandId, $reply->module, $reply->subject_type, $reply->subject_id, $root->id, 'visible');

    expect(InboxNotification::withoutBrandScope()->where('recipient_id', $rootOwner)->count())->toBe(1);
});

it('notifies nobody about a reply when the recipient may no longer see the subject, and never breaks the post', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    $id = (string) Str::ulid();
    $type = interactionsFakeSubjectType([], [$id], type: 'invisible-'.Str::lower(Str::random(6)));
    app(SubjectTypeRegistry::class)->register($type);
    $subject = new Subject($type, $id, $brandId);
    $rootAuthor = replyNoticeMember($brandId);
    $root = app(PostComment::class)->handle($subject, $rootAuthor, 'Root');

    $reply = app(PostComment::class)->handle($subject, replyNoticeMember($brandId), 'Reply', $root);

    expect($reply->exists)->toBeTrue()
        ->and(InboxNotification::withoutBrandScope()->count())->toBe(0);
});

it('swallows a notification failure: a recipient the read model never heard of does not break the post', function (): void {
    $brand = $this->withBrand();
    $subject = interactionsSubject((string) Str::ulid());
    // No UserRegistered for the root author: SendMessage cannot resolve an address.
    $root = app(PostComment::class)->handle($subject, User::factory()->create(), 'Root');

    $reply = app(PostComment::class)->handle($subject, replyNoticeMember((string) $brand->getKey()), 'Reply', $root);

    expect($reply->exists)->toBeTrue()
        ->and(InboxNotification::withoutBrandScope()->count())->toBe(0);
});

it('offers mail only to a recipient who opted in', function (): void {
    [, $subject, $rootAuthor, $replier, $root] = replyNoticeScene($this->withBrand());

    NotificationPreference::query()->create([
        'recipient_id' => (string) $rootAuthor->getKey(),
        'topic_key' => 'interactions.replies',
        'channel' => 'mail',
        'enabled' => true,
    ]);
    app(PostComment::class)->handle($subject, $replier, 'A reply by mail too', $root);

    expect(InboxNotification::withoutBrandScope()->where('recipient_id', (string) $rootAuthor->getKey())->count())->toBe(1)
        ->and(MessageRecord::withoutBrandScope()->where('channel', 'mail')->where('recipient_id', (string) $rootAuthor->getKey())->count())->toBe(1);
});

it('lists the topic on the preferences page with mail and push off until they are enabled', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $channelsOf = fn () => function ($topics): bool {
        $row = collect($topics)->firstWhere('key', 'interactions.replies');

        return $row !== null && collect($row['channels'])->all() === [
            ['channel' => 'in_app', 'enabled' => true],
            ['channel' => 'mail', 'enabled' => false],
            ['channel' => 'push', 'enabled' => false],
        ];
    };

    $this->actingAs($user)->get('/settings/notifications')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('topics', $channelsOf()));
});

it('shows the in-app row at once and leaves the opted-in mail to the digest window', function (): void {
    [, $subject, $rootAuthor, $replier, $root] = replyNoticeScene($this->withBrand());

    NotificationPreference::query()->create([
        'recipient_id' => (string) $rootAuthor->getKey(),
        'topic_key' => 'interactions.replies',
        'channel' => 'mail',
        'enabled' => true,
    ]);
    app(PostComment::class)->handle($subject, $replier, 'A reply', $root);

    expect(MessageRecord::withoutBrandScope()->where('channel', 'in_app')->sole()->status)->toBe(MessageStatus::Sent)
        ->and(MessageRecord::withoutBrandScope()->where('channel', 'mail')->sole()->status)->toBe(MessageStatus::Held);
});

it('refuses a topic that lists a channel as both default and opt-in', function (): void {
    new Topic(key: 'test.both', label: 'Both', defaultChannels: [Channel::InApp], optInChannels: [Channel::InApp]);
})->throws(InvalidArgumentException::class);

it('links with an absolute address, and with none when the brand answers on no host', function (): void {
    $brand = $this->withBrand();
    [, $subject, $rootAuthor, $replier, $root] = replyNoticeScene($brand);
    BrandDomain::factory()->create(['brand_id' => $brand->getKey(), 'host' => 'sxlan.reply.test', 'is_primary' => true]);

    app(PostComment::class)->handle($subject, $replier, 'With a host', $root);

    $row = InboxNotification::withoutBrandScope()->where('recipient_id', (string) $rootAuthor->getKey())->sole();
    expect($row->url)->toStartWith('http')->and($row->url)->toContain('sxlan.reply.test');

    // The same brand with its domain gone: no relative link goes out (mail has no origin to resolve it).
    BrandDomain::query()->where('brand_id', $brand->getKey())->delete();
    InboxNotification::withoutBrandScope()->delete();

    app(PostComment::class)->handle($subject, $replier, 'Without a host', $root);

    expect(InboxNotification::withoutBrandScope()->where('recipient_id', (string) $rootAuthor->getKey())->sole()->url)->toBeNull();
});

it('notifies when a console moderator approves the reply on the admin host, where no brand is resolved', function (): void {
    [$brandId, $subject, $rootAuthor, $replier] = replyNoticeScene($this->withBrand(), CommentMode::Premoderated);
    $moderator = (string) User::factory()->create()->getKey();
    $root = app(PostComment::class)->handle($subject, replyNoticeMember($brandId), 'Waiting root');
    app(ApproveComment::class)->handle($root, $moderator);
    $reply = app(PostComment::class)->handle($subject, $replier, 'Pending reply', $root->refresh());

    app(BrandContext::class)->forget();
    app(ApproveComment::class)->handle($reply->refresh(), $moderator);

    expect(InboxNotification::withoutBrandScope()->where('recipient_id', $root->author_user_id)->count())->toBe(1);
});

it('notifies nobody about a reply whose root comment was removed meanwhile', function (): void {
    [$brandId, $subject, , $replier] = replyNoticeScene($this->withBrand(), CommentMode::Premoderated);
    $moderator = (string) User::factory()->create()->getKey();
    $root = app(PostComment::class)->handle($subject, replyNoticeMember($brandId), 'Waiting root');
    app(ApproveComment::class)->handle($root, $moderator);
    $reply = app(PostComment::class)->handle($subject, $replier, 'Pending reply', $root->refresh());

    app(RemoveComment::class)->handle($root->refresh(), $moderator);
    app(ApproveComment::class)->handle($reply->refresh(), $moderator);

    expect(InboxNotification::withoutBrandScope()->count())->toBe(0);
});
