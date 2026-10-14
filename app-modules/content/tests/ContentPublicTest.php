<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Konventix\Content\Enums\ContentType;
use Konventix\Content\Enums\Urgency;
use Konventix\Content\Models\Author;
use Konventix\Content\Models\ContentEntry;
use Konventix\Identity\Events\BrandMembershipProfileUpdated;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\Interactions\PostComment;
use Konventix\Platform\Interactions\Subjects;

use function Pest\Laravel\actingAs;

/**
 * The reader's surface: listing, detail, comments, and the urgent-
 * announcement feed behind the site-wide banner. Brand scoping here is
 * `BelongsToBrand`'s global scope — these are brand-host routes.
 */
it('lists live news and announcements, newest first', function (): void {
    $this->withBrand();

    ContentEntry::factory()->published()->create([
        'title' => 'Older piece',
        'published_at' => now()->subDays(2),
    ]);
    ContentEntry::factory()->announcement()->published()->create([
        'title' => 'Newer announcement',
        'published_at' => now()->subHour(),
    ]);
    // Drafts, scheduled entries and pages are not the news listing.
    ContentEntry::factory()->create(['title' => 'Still a draft']);
    ContentEntry::factory()->published()->create([
        'type' => ContentType::Page,
        'title' => 'A page',
    ]);

    $this->get('/news')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('content/Index')
            ->has('entries.data', 2)
            ->where('entries.data.0.title', 'Newer announcement')
            ->where('entries.data.1.title', 'Older piece')
            // A listing ships teasers, not forty article bodies.
            ->where('entries.data.0.body', null));
});

it('hides login-required entries from a guest, in the list and by slug', function (): void {
    // D-CNT-07: audience is a visibility rule. A 404 rather than a redirect,
    // so the response does not confirm the slug exists.
    $this->withBrand();

    ContentEntry::factory()->published()->loggedInOnly()->create(['slug' => 'members-only']);

    $this->get('/news')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('entries.data', 0));

    $this->get('/news/members-only')->assertNotFound();
});

it('shows a login-required entry to an account', function (): void {
    $this->withBrand();

    $user = User::factory()->create();
    ContentEntry::factory()->published()->loggedInOnly()->create([
        'slug' => 'members-only',
        'title' => 'For members',
    ]);

    actingAs($user)
        ->get('/news/members-only')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('content/Show')
            ->where('entry.title', 'For members'));
});

it('404s an entry that is not live', function (): void {
    $this->withBrand();

    ContentEntry::factory()->create(['slug' => 'draft-piece']);

    $this->get('/news/draft-piece')->assertNotFound();
});

it('bylines with the handle from the author read model, never the name or an account id', function (): void {
    // ADR-0004: Content may not read Identity's tables, so the handle
    // arrives by event and lives in Content's own projection. ADR-0065: the
    // page gets the handle and nothing else about the person — no profile
    // link while Community is off for this brand.
    $brand = $this->withBrand();

    $user = User::factory()->create();

    event(new UserRegistered(
        userId: $user->id,
        brandId: (string) $brand->getKey(),
        email: $user->email,
        displayName: 'Ada Editor',
        username: 'ada-editor',
        locale: 'de',
        registeredAt: now()->toIso8601String(),
    ));

    $entry = ContentEntry::factory()->published()->create([
        'slug' => 'bylined',
        'author_user_id' => $user->id,
    ]);

    expect(Author::query()->whereKey($user->id)->value('display_name'))->toBe('Ada Editor')
        ->and(Author::query()->whereKey($user->id)->value('username'))->toBe('ada-editor');

    $this->get("/news/{$entry->slug}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('entry.authorUsername', 'ada-editor')
            ->where('entry.authorProfileUrl', null)
            ->missing('entry.authorName'));

    $this->get('/news')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('entries.data.0.authorUsername', 'ada-editor')
            ->where('entries.data.0.authorProfileUrl', null)
            ->missing('entries.data.0.authorName'));
});

function contentPublicProjectProfile(string $userId, string $brandId, string $username, string $visibility): void
{
    event(new UserProfileUpdated(
        userId: $userId,
        email: $username.'@example.test',
        displayName: 'Ada Editor',
        username: $username,
        tagline: null,
        statusEmoji: null,
        socialLinks: [],
        visibility: $visibility,
        listedInAttendees: false,
        locale: 'de',
        updatedAt: now()->toIso8601String(),
    ));
    event(new BrandMembershipProfileUpdated(
        userId: $userId,
        brandId: $brandId,
        avatarUrl: null,
        bannerUrl: null,
        firstSeenAt: now()->subDay()->toIso8601String(),
        updatedAt: now()->toIso8601String(),
    ));
}

it('links the byline to the profile only while Community is active for the brand', function (): void {
    // The URL is the server's call (ADR-0065 point 2): `/u/{username}` on
    // this host, and only when the module gate would let the page answer.
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $user = User::factory()->create(['username' => 'ada-editor']);

    event(new UserRegistered(
        userId: $user->id,
        brandId: (string) $brand->getKey(),
        email: $user->email,
        displayName: 'Ada Editor',
        username: 'ada-editor',
        locale: 'de',
        registeredAt: now()->toIso8601String(),
    ));

    contentPublicProjectProfile($user->id, (string) $brand->getKey(), 'ada-editor', 'public');

    $entry = ContentEntry::factory()->published()->withComments()->create([
        'slug' => 'bylined',
        'author_user_id' => $user->id,
    ]);
    $subject = app(Subjects::class)->resolve('content', 'entry', $entry->id, null);
    app(PostComment::class)->handle($subject, $user, 'Hello from the byline test.');

    $this->get("/news/{$entry->slug}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('entry.authorProfileUrl', '/u/ada-editor')
            ->where('comments.comments.0.authorHandle', 'ada-editor')
            ->where('comments.comments.0.authorProfileUrl', url('/u/ada-editor'))
            ->missing('comments.comments.0.authorName'));

    $this->get('/news')
        ->assertInertia(fn ($page) => $page->where('entries.data.0.authorProfileUrl', '/u/ada-editor'));
});

it('re-projects the author name and handle when the profile changes', function (): void {
    $user = User::factory()->create();

    event(new UserRegistered(
        userId: $user->id,
        brandId: (string) $this->withBrand()->getKey(),
        email: $user->email,
        displayName: 'Original Name',
        username: 'original-name',
        locale: 'de',
        registeredAt: now()->toIso8601String(),
    ));

    event(new UserProfileUpdated(
        userId: $user->id,
        email: $user->email,
        displayName: 'Renamed',
        username: 'renamed',
        tagline: null,
        statusEmoji: null,
        socialLinks: [],
        visibility: 'internal',
        listedInAttendees: false,
        locale: 'de',
        updatedAt: now()->toIso8601String(),
    ));

    expect(Author::query()->count())->toBe(1)
        ->and(Author::query()->whereKey($user->id)->value('display_name'))->toBe('Renamed')
        ->and(Author::query()->whereKey($user->id)->value('username'))->toBe('renamed');
});

it('renders the entry\'s first comment page from the interactions service', function (): void {
    $this->withBrand();
    $entry = ContentEntry::factory()->published()->create(['comments_enabled' => true]);
    $subject = app(Subjects::class)->resolve('content', 'entry', $entry->id, null);
    app(PostComment::class)->handle($subject, User::factory()->create(['username' => 'newsfan']), 'First!');

    $this->get("/news/{$entry->slug}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('entry.id', $entry->id)
            ->where('comments.total', 1)
            ->where('comments.comments.0.authorHandle', 'newsfan')
            ->where('comments.mode', 'open'));
});

it('redirects the retired comment moderation page to the moderation queue', function (): void {
    $brand = $this->withBrand();
    [$operator, $admin] = interactionsConsole($brand, host: 'admin.content-redirect.test');

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/content-comments")
        ->assertRedirect('/admin/moderation?kind=pending');
});

it('feeds the banner urgent live announcements only', function (): void {
    $this->withBrand();

    ContentEntry::factory()->announcement(Urgency::Urgent)->published()->create([
        'title' => 'Hall B evacuated',
    ]);
    ContentEntry::factory()->announcement(Urgency::Normal)->published()->create([
        'title' => 'Cloakroom opens at nine',
    ]);
    ContentEntry::factory()->announcement(Urgency::Urgent)->create([
        'title' => 'Draft emergency',
    ]);
    ContentEntry::factory()->published()->create(['title' => 'Just news']);

    $response = $this->getJson('/announcements')->assertOk();

    expect($response->json('announcements'))->toHaveCount(1)
        ->and($response->json('announcements.0.title'))->toBe('Hall B evacuated');
});

it('keeps login-required announcements out of a guest banner', function (): void {
    $this->withBrand();

    ContentEntry::factory()->announcement(Urgency::Urgent)->published()->loggedInOnly()->create();

    expect($this->getJson('/announcements')->json('announcements'))->toHaveCount(0);
});

/**
 * `/news` had no route into it from anywhere in the UI: readers arrived only
 * from a link somebody else sent them. Content contributes the entry itself
 * (ADR-0003), so the topbar stays free of module knowledge.
 */
it('offers the news listing from the brand topbar', function (): void {
    $this->withBrand();

    $this->get('/')
        ->assertInertia(function (AssertableInertia $page): void {
            $entry = collect($page->toArray()['props']['nav'])->firstWhere('label', 'News');

            expect($entry)->not->toBeNull()
                ->and($entry['url'])->toBe('/news');
        });
});

it('prints no profile link a viewer could not open, and links it for a fellow member', function (): void {
    // `/u/{username}` answers 404 on purpose for every denial (ADR-0051 §7), so
    // a link the viewer cannot follow must not be printed at all (Inertia would
    // show that 404 in a modal).
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $author = User::factory()->create(['username' => 'ada-private']);
    event(new UserRegistered(
        userId: $author->id,
        brandId: (string) $brand->getKey(),
        email: $author->email,
        displayName: 'Ada Private',
        username: 'ada-private',
        locale: 'de',
        registeredAt: now()->toIso8601String(),
    ));
    contentPublicProjectProfile($author->id, (string) $brand->getKey(), 'ada-private', 'internal');

    $entry = ContentEntry::factory()->published()->withComments()->create([
        'slug' => 'private-byline',
        'author_user_id' => $author->id,
    ]);
    app(PostComment::class)->handle(app(Subjects::class)->resolve('content', 'entry', $entry->id, null), $author, 'Mine.');

    $this->get('/news/private-byline')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('entry.authorUsername', 'ada-private')
            ->where('entry.authorProfileUrl', null)
            ->where('comments.comments.0.authorProfileUrl', null));

    $viewer = User::factory()->create();
    event(new BrandMembershipProfileUpdated(
        userId: $viewer->id,
        brandId: (string) $brand->getKey(),
        avatarUrl: null,
        bannerUrl: null,
        firstSeenAt: now()->subDay()->toIso8601String(),
        updatedAt: now()->toIso8601String(),
    ));

    $this->actingAs($viewer)->get('/news/private-byline')
        ->assertInertia(fn ($page) => $page
            ->where('entry.authorProfileUrl', '/u/ada-private')
            ->where('comments.comments.0.authorProfileUrl', url('/u/ada-private')));
});
