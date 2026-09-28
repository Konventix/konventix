<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Content\Actions\PublishEntry;
use Konventix\Content\Enums\CommentState;
use Konventix\Content\Enums\ContentType;
use Konventix\Content\Enums\NotificationAudience;
use Konventix\Content\Enums\PublicationState;
use Konventix\Content\Enums\Urgency;
use Konventix\Content\Events\AnnouncementPublished;
use Konventix\Content\Events\ContentEntryPublished;
use Konventix\Content\Models\ContentComment;
use Konventix\Content\Models\ContentEntry;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Mime\Email;

/**
 * ADR-0029: Content's operator-console surface — the editorial index, the
 * entry editor, the lifecycle endpoints and the moderation queue.
 *
 * Helper name prefixed with the module: Pest helpers are process-global
 * across every module's test files (.ai/rules/tests.md).
 */
function contentOperator(array $permissions = [
    'platform.access-admin',
    'content.view-entries',
    'content.manage-entries',
    'content.publish-entries',
    'content.moderate-comments',
]): array
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.content.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Operator Admin',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

it('404s the content index on a brand host', function (): void {
    contentOperator();

    $this->get('http://localhost/admin/content')->assertNotFound();
});

it('403s an admin without the view-entries capability', function (): void {
    [, $admin] = contentOperator(['platform.access-admin']);

    $this->actingAs($admin)
        ->get('http://admin.content.test/admin/content')
        ->assertForbidden();
});

it('lists entries across brands and filters by state', function (): void {
    [$operator, $admin] = contentOperator();

    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    $draft = ContentEntry::factory()->create(['title' => 'Draft piece']);
    ContentEntry::factory()->published()->create(['title' => 'Live piece']);

    $this->actingAs($admin)
        ->get('http://admin.content.test/admin/content?state=draft')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/content/Index')
            ->has('entries.data', 1)
            ->where('entries.data.0.id', $draft->id)
            ->where('entries.data.0.brandName', $brand->name)
            ->where('filters.state', 'draft'));
});

it('creates an entry as a draft, whatever the editor pressed', function (): void {
    [, $admin] = contentOperator();

    $brand = $this->withBrand();

    $this->actingAs($admin)
        ->post('http://admin.content.test/admin/content', [
            'brand_id' => $brand->id,
            'type' => 'news',
            'title' => 'Doors open at ten',
            'slug' => 'doors-open-at-ten',
            'audience' => 'everyone',
            'commentsEnabled' => false,
        ])
        ->assertRedirect();

    $entry = ContentEntry::withoutBrandScope()->where('slug', 'doors-open-at-ten')->sole();

    expect($entry->state)->toBe(PublicationState::Draft)
        ->and($entry->brand_id)->toBe($brand->id)
        ->and($entry->author_user_id)->toBe($admin->id)
        ->and($entry->published_at)->toBeNull();
});

it('refuses a slug already taken inside the same brand', function (): void {
    [, $admin] = contentOperator();

    $brand = $this->withBrand();
    ContentEntry::factory()->create(['slug' => 'taken']);

    $this->actingAs($admin)
        ->post('http://admin.content.test/admin/content', [
            'brand_id' => $brand->id,
            'type' => 'news',
            'title' => 'Another one',
            'slug' => 'taken',
            'audience' => 'everyone',
            'commentsEnabled' => false,
        ])
        ->assertSessionHasErrors('slug');

    expect(ContentEntry::withoutBrandScope()->where('slug', 'taken')->count())->toBe(1);
});

it('drops urgency on a type that has no notification meaning', function (): void {
    [, $admin] = contentOperator();

    $brand = $this->withBrand();

    $this->actingAs($admin)
        ->post('http://admin.content.test/admin/content', [
            'brand_id' => $brand->id,
            'type' => 'news',
            'title' => 'Not an announcement',
            'slug' => 'not-an-announcement',
            'audience' => 'everyone',
            'commentsEnabled' => false,
            'urgency' => 'urgent',
        ])
        ->assertRedirect();

    expect(ContentEntry::withoutBrandScope()->where('slug', 'not-an-announcement')->sole()->urgency)
        ->toBeNull();
});

it('edits a live entry without republishing it', function (): void {
    // The point of the Action split: saving content is not a publishing act,
    // or an announcement would notify everyone again on every typo fix.
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->announcement()->published()->create([
        'slug' => 'keynote-moved',
        'title' => 'Keynote moved',
    ]);
    $publishedAt = $entry->published_at;

    Event::fake([ContentEntryPublished::class, AnnouncementPublished::class]);

    $this->actingAs($admin)
        ->put("http://admin.content.test/admin/content/{$entry->id}", [
            'type' => 'announcement',
            'title' => 'Keynote moved to 11:00',
            'slug' => 'keynote-moved',
            'audience' => 'everyone',
            'commentsEnabled' => true,
            'urgency' => 'urgent',
        ])
        ->assertRedirect();

    $entry->refresh();

    expect($entry->title)->toBe('Keynote moved to 11:00')
        ->and($entry->state)->toBe(PublicationState::Published)
        ->and($entry->published_at->equalTo($publishedAt))->toBeTrue()
        ->and($entry->comments_enabled)->toBeTrue();

    Event::assertNotDispatched(ContentEntryPublished::class);
    Event::assertNotDispatched(AnnouncementPublished::class);
});

it('publishes from the console and emits the contract event', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->create();

    Event::fake([ContentEntryPublished::class]);

    $this->actingAs($admin)
        ->post("http://admin.content.test/admin/content/{$entry->id}/publish")
        ->assertRedirect();

    expect($entry->refresh()->state)->toBe(PublicationState::Published);

    Event::assertDispatched(ContentEntryPublished::class);
});

it('schedules instead of publishing when the moment is in the future', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->create();

    Event::fake([ContentEntryPublished::class]);

    $this->actingAs($admin)
        ->post("http://admin.content.test/admin/content/{$entry->id}/publish", [
            'publishedAt' => now()->addDay()->toDateTimeString(),
        ])
        ->assertRedirect();

    expect($entry->refresh()->state)->toBe(PublicationState::Scheduled);

    // Nothing is announced until it is actually live.
    Event::assertNotDispatched(ContentEntryPublished::class);
});

it('stores a publish moment sent as an ISO instant with an offset in UTC (#246)', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->create();

    // What the editor's browser sends after #246: the wall clock they typed,
    // resolved against their own zone. 22:00 in Berlin is 20:00 UTC, and the
    // zone-less column has to hold the latter — Eloquent formats a Carbon in
    // whatever zone the instance carries, so a value parsed as `+02:00` would
    // otherwise be written down as its own digits and read back two hours
    // wrong (the shape #237 settled).
    $this->actingAs($admin)
        ->post("http://admin.content.test/admin/content/{$entry->id}/publish", [
            'publishedAt' => '2099-06-08T22:00:00+02:00',
        ])
        ->assertRedirect();

    expect($entry->refresh()->published_at->utc()->toDateTimeString())->toBe('2099-06-08 20:00:00');
});

it('schedules an entry planned for the next minute in the editor\'s own zone (#246)', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->create();

    // A minute away is the sharpest version of the bug: read in the wrong
    // zone, "in a minute" becomes hours in the past and the entry goes live
    // immediately instead of being scheduled.
    $moment = CarbonImmutable::now()->addMinute()->setTimezone('Europe/Berlin');

    $this->actingAs($admin)
        ->post("http://admin.content.test/admin/content/{$entry->id}/publish", [
            'publishedAt' => $moment->toIso8601String(),
        ])
        ->assertRedirect();

    expect($entry->refresh()->state)->toBe(PublicationState::Scheduled)
        ->and($entry->published_at->utc()->toDateTimeString())
        ->toBe($moment->utc()->toDateTimeString());
});

it('hands the console publish and update timestamps as instants, not naked UTC digits (#246)', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->published()->create();

    // `formatDateTime()` reads an offset; a bare "2026-09-08 20:00:00" is
    // parsed as the reader's own wall clock and the console confirms the very
    // value that is wrong (#208, #246).
    $expected = $entry->published_at->toIso8601String();

    $this->actingAs($admin)
        ->get('http://admin.content.test/admin/content')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('entries.data.0.publishedAt', $expected));

    $this->actingAs($admin)
        ->get("http://admin.content.test/admin/content/{$entry->id}/edit")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('entry.publishedAt', $expected));
});

it('unpublishes and archives from the console', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->published()->create();

    $this->actingAs($admin)
        ->post("http://admin.content.test/admin/content/{$entry->id}/unpublish")
        ->assertRedirect();

    expect($entry->refresh()->state)->toBe(PublicationState::Unpublished);

    $this->actingAs($admin)
        ->post("http://admin.content.test/admin/content/{$entry->id}/archive")
        ->assertRedirect();

    expect($entry->refresh()->state)->toBe(PublicationState::Archived);
});

it('lets an author edit but refuses to let them publish', function (): void {
    // Content splits authoring from publishing precisely so this is possible.
    [, $author] = contentOperator([
        'platform.access-admin',
        'content.view-entries',
        'content.manage-entries',
    ]);

    $this->withBrand();
    $entry = ContentEntry::factory()->create(['slug' => 'authored']);

    $this->actingAs($author)
        ->put("http://admin.content.test/admin/content/{$entry->id}", [
            'type' => 'news',
            'title' => 'Edited by the author',
            'slug' => 'authored',
            'audience' => 'everyone',
            'commentsEnabled' => false,
        ])
        ->assertRedirect();

    $this->actingAs($author)
        ->post("http://admin.content.test/admin/content/{$entry->id}/publish")
        ->assertForbidden();

    expect($entry->refresh())
        ->title->toBe('Edited by the author')
        ->state->toBe(PublicationState::Draft);
});

it('offers the editor only the transitions the Actions accept', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->published()->create();

    $this->actingAs($admin)
        ->get("http://admin.content.test/admin/content/{$entry->id}/edit")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/content/Edit')
            ->where('entry.type', ContentType::News->value)
            ->where('transitions', ['unpublish', 'archive']));
});

it('opens the moderation queue on what needs attention', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->published()->withComments()->create();
    $pending = ContentComment::factory()->pending()->create(['content_entry_id' => $entry->id]);
    $reported = ContentComment::factory()->create([
        'content_entry_id' => $entry->id,
        'report_count' => 3,
    ]);
    // Approved and unreported — settled, so not in the queue.
    ContentComment::factory()->create(['content_entry_id' => $entry->id]);

    $this->actingAs($admin)
        ->get('http://admin.content.test/admin/content-comments')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/content/comments/Index')
            ->has('comments.data', 2)
            ->where('comments.data.0.entryTitle', $entry->title));

    expect(ContentComment::withoutBrandScope()->whereKey([$pending->id, $reported->id])->count())->toBe(2);
});

it('hides a comment from the queue and records who did it', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $comment = ContentComment::factory()->create();

    $this->actingAs($admin)
        ->post("http://admin.content.test/admin/content-comments/{$comment->id}", ['state' => 'hidden'])
        ->assertRedirect();

    $comment->refresh();

    expect($comment->state)->toBe(CommentState::Hidden)
        ->and($comment->moderated_by_user_id)->toBe($admin->id)
        ->and($comment->moderated_at)->not->toBeNull();
});

it('403s moderation without the moderate-comments capability', function (): void {
    [, $admin] = contentOperator(['platform.access-admin', 'content.view-entries']);

    $this->withBrand();
    $comment = ContentComment::factory()->create();

    $this->actingAs($admin)
        ->post("http://admin.content.test/admin/content-comments/{$comment->id}", ['state' => 'hidden'])
        ->assertForbidden();

    expect($comment->refresh()->state)->toBe(CommentState::Approved);
});

/**
 * The console runs on the admin host and resolves no brand (ADR-0029), so a
 * "look at it" link has to name the brand's own domain — `route()` here would
 * point back at the console. Proved from both surfaces the editor uses.
 */
it('links a live entry at its own brand\'s domain, from the index and the editor', function (): void {
    [$operator, $admin] = contentOperator();

    // The base TestCase's brand answers on `localhost`.
    $this->withBrand()->forceFill(['operator_id' => $operator->getKey()])->save();
    $entry = ContentEntry::factory()->published()->create(['slug' => 'doors-open-late']);

    $expected = 'http://localhost/news/doors-open-late';

    $this->actingAs($admin)
        ->get('http://admin.content.test/admin/content')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('entries.data.0.publicUrl', $expected));

    $this->actingAs($admin)
        ->get("http://admin.content.test/admin/content/{$entry->id}/edit")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('entry.publicUrl', $expected));
});

it('offers no public link for an entry no reader can reach yet', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    // A draft has no public page at all, and a link that 404s is worse than
    // no link: the console has no preview surface to offer instead.
    $entry = ContentEntry::factory()->create(['slug' => 'after-show-report']);

    $this->actingAs($admin)
        ->get('http://admin.content.test/admin/content')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('entries.data.0.publicUrl', null));

    $this->actingAs($admin)
        ->get("http://admin.content.test/admin/content/{$entry->id}/edit")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('entry.publicUrl', null));
});

it('defaults the brand filter to the console selection and lets the list clear it', function (): void {
    [$operator, $admin] = contentOperator();

    $sxlan = $this->withBrand(Brand::factory()->for($operator)->create(['name' => 'SXLan']));
    ContentEntry::factory()->create(['title' => 'SXLan news']);

    $this->withBrand(Brand::factory()->for($operator)->create(['name' => 'Xpertise']));
    ContentEntry::factory()->create(['title' => 'Xpertise news']);

    $this->actingAs($admin)
        ->put('http://admin.content.test/admin/selection', ['brandId' => $sxlan->getKey(), 'eventId' => null])
        ->assertRedirect();

    $this->actingAs($admin)
        ->get('http://admin.content.test/admin/content')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.brand', $sxlan->getKey())
            ->count('entries.data', 1)
            ->where('entries.data.0.title', 'SXLan news'));

    // A default, not a scope: "all brands" is a legitimate console view.
    $this->actingAs($admin)
        ->get('http://admin.content.test/admin/content?brand=all')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.brand', null)
            ->count('entries.data', 2));

    // And it stays cleared while the operator keeps working: the toolbar
    // carries `brand=all` into every later search or sort, because an absent
    // `brand` would mean "never chose" and hand the selection back.
    $this->actingAs($admin)
        ->get('http://admin.content.test/admin/content?brand=all&search=news')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.brand', null)
            ->count('entries.data', 2));
});

/**
 * Slice 22: the console named people by their ULID. Content keeps its own
 * author read model for exactly this — Identity's tables stay out of reach
 * (ADR-0004) — so the queue and the entry list read from it, and the test
 * fills it the only way anything ever does: Identity's event.
 */
it('shows the moderation queue an author name and a link to the account, never a bare ULID', function (): void {
    [, $admin] = contentOperator();

    $brand = $this->withBrand();
    $author = User::factory()->create();

    event(new UserRegistered(
        userId: $author->id,
        brandId: (string) $brand->getKey(),
        email: $author->email,
        displayName: 'Ada Lovelace',
        username: 'ada-lovelace',
        locale: 'de',
        registeredAt: now()->toIso8601String(),
    ));

    $entry = ContentEntry::factory()->published()->withComments()->create([
        'author_user_id' => $author->id,
    ]);
    ContentComment::factory()->pending()->create([
        'content_entry_id' => $entry->id,
        'author_user_id' => $author->id,
    ]);

    $this->actingAs($admin)
        ->get('http://admin.content.test/admin/content-comments')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('comments.data.0.authorName', 'Ada Lovelace')
            ->where('comments.data.0.authorUrl', route('admin.users.edit', $author->id, absolute: false)));

    $this->actingAs($admin)
        ->get('http://admin.content.test/admin/content')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('entries.data.0.authorName', 'Ada Lovelace'));
});

it('names an author the projection never saw "Participant" rather than showing the ULID', function (): void {
    // An account older than the projection, until `identity:replay-profiles`
    // has run for it. The public page reads the same way, so the console
    // does not invent a second vocabulary for the same gap.
    [, $admin] = contentOperator();

    $this->withBrand();
    $author = User::factory()->create();

    $entry = ContentEntry::factory()->published()->withComments()->create([
        'author_user_id' => null,
    ]);
    ContentComment::factory()->pending()->create([
        'content_entry_id' => $entry->id,
        'author_user_id' => $author->id,
    ]);

    $this->actingAs($admin)
        ->get('http://admin.content.test/admin/content-comments')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('comments.data.0.authorName', 'Participant')
            ->where('comments.data.0.authorUrl', route('admin.users.edit', $author->id, absolute: false)));

    // An entry credited to nobody says nothing, rather than crediting a
    // "Participant" who does not exist.
    $this->actingAs($admin)
        ->get('http://admin.content.test/admin/content')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('entries.data.0.authorName', null));
});

it('moves the moderation state filter onto the declared contract and defaults the brand from the selection', function (): void {
    [$operator, $admin] = contentOperator();

    $sxlan = $this->withBrand(Brand::factory()->for($operator)->create(['name' => 'SXLan']));
    $sxlanEntry = ContentEntry::factory()->published()->withComments()->create(['title' => 'SXLan piece']);
    ContentComment::factory()->pending()->create(['content_entry_id' => $sxlanEntry->id]);

    $this->withBrand(Brand::factory()->for($operator)->create(['name' => 'Xpertise']));
    $xpertiseEntry = ContentEntry::factory()->published()->withComments()->create(['title' => 'Xpertise piece']);
    ContentComment::factory()->pending()->create(['content_entry_id' => $xpertiseEntry->id]);

    // Nonsense in the query string is dropped by the contract rather than
    // reaching the query — and it is dropped, not silently corrected.
    $this->actingAs($admin)
        ->get('http://admin.content.test/admin/content-comments?state=bogus')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.state', null)
            ->count('comments.data', 2));

    $this->actingAs($admin)
        ->put('http://admin.content.test/admin/selection', ['brandId' => $sxlan->getKey(), 'eventId' => null])
        ->assertRedirect();

    $this->actingAs($admin)
        ->get('http://admin.content.test/admin/content-comments')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.brand', $sxlan->getKey())
            ->count('comments.data', 1)
            ->where('comments.data.0.entryTitle', 'SXLan piece'));

    // A default, not a scope: the queue spans every brand when asked to.
    $this->actingAs($admin)
        ->get('http://admin.content.test/admin/content-comments?brand=all')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.brand', null)
            ->count('comments.data', 2));
});

it('sorts the moderation queue by reaction_count', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->published()->withComments()->create();
    $liked = ContentComment::factory()->create(['content_entry_id' => $entry->id, 'reaction_count' => 5]);
    ContentComment::factory()->create(['content_entry_id' => $entry->id, 'reaction_count' => 1]);

    $this->actingAs($admin)
        ->get('http://admin.content.test/admin/content-comments?state=all&sort=reaction_count&dir=desc')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('comments.data.0.id', $liked->id)
            ->where('comments.data.0.reactionCount', 5));
});

it('sends a test mail of a draft announcement to the listed addresses without publishing it', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->announcement()->mailFullText()->create([
        'slug' => 'welcome',
        'title' => 'Welcome',
        'body' => "Hello everyone.\n\nThe doors open at noon.",
    ]);

    Event::fake([AnnouncementPublished::class, ContentEntryPublished::class]);

    $this->actingAs($admin)
        ->post("http://admin.content.test/admin/content/{$entry->id}/test-mail", [
            'addresses' => ['one@example.test', 'two@example.test'],
        ])
        ->assertRedirect();

    expect($entry->refresh()->state)->toBe(PublicationState::Draft);
    Event::assertNotDispatched(AnnouncementPublished::class);
    Event::assertNotDispatched(ContentEntryPublished::class);

    // One mail per listed address; the switch is on, so the body's second
    // paragraph travels in each of them.
    $mails = collect(Mail::mailer()->getSymfonyTransport()->messages())
        ->map(fn ($message): Email => $message->getOriginalMessage());

    expect($mails)->toHaveCount(2)
        ->and($mails->every(fn (Email $mail): bool => str_contains((string) $mail->getHtmlBody(), 'The doors open at noon.')))->toBeTrue();
});

it('refuses more than ten, duplicate or invalid test addresses', function (array $addresses, string $field): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->announcement()->create();

    $this->actingAs($admin)
        ->post("http://admin.content.test/admin/content/{$entry->id}/test-mail", ['addresses' => $addresses])
        ->assertInvalid([$field]);

    expect(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(0);
})->with([
    // Eleven distinct addresses: one over the cap of ten.
    'more than ten' => [array_map(fn (int $n): string => "tester{$n}@example.test", range(1, 11)), 'addresses'],
    'a duplicate' => [['same@example.test', 'same@example.test'], 'addresses.1'],
    'a duplicate in other case' => [['same@example.test', 'Same@Example.test'], 'addresses.1'],
    'not an address' => [['ok@example.test', 'not-an-address'], 'addresses.1'],
]);

it('refuses a test mail for an entry that is not an announcement', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->create(['type' => ContentType::News]);

    $this->actingAs($admin)
        ->post("http://admin.content.test/admin/content/{$entry->id}/test-mail", ['addresses' => ['one@example.test']])
        ->assertInvalid(['addresses']);

    expect(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(0);
});

it('403s a test mail without the manage-entries capability', function (): void {
    [, $admin] = contentOperator(['platform.access-admin', 'content.view-entries']);

    $this->withBrand();
    $entry = ContentEntry::factory()->announcement()->create();

    $this->actingAs($admin)
        ->post("http://admin.content.test/admin/content/{$entry->id}/test-mail", ['addresses' => ['one@example.test']])
        ->assertForbidden();

    expect(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(0);
});

it('shows the wave summary, the log link and the operator\'s own address on an announcement\'s editor', function (): void {
    [, $admin] = contentOperator([
        'platform.access-admin',
        'content.view-entries',
        'content.manage-entries',
        'messaging.view-message-log',
    ]);

    $brand = $this->withBrand();
    announcementWaveMember($brand->getKey(), 'member@example.test', null);

    // Urgent: a normal announcement's mail may wait for the member's digest,
    // and this test wants the one mail sent.
    $entry = ContentEntry::factory()->announcement(Urgency::Urgent)->mailFullText()->create([
        'body' => "Hello everyone.\n\nThe doors open at noon.",
    ]);
    $news = ContentEntry::factory()->create(['type' => ContentType::News]);

    app(PublishEntry::class)->handle($entry);
    // The wave's mail waits for the every-minute flush, which paces it.
    $this->artisan('messaging:flush-held')->assertSuccessful();

    // One member, one mail: sent 1 of 1.
    $this->actingAs($admin)
        ->get("http://admin.content.test/admin/content/{$entry->id}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('mailWave.sent', 1)
            ->where('mailWave.total', 1)
            ->where('mailLogUrl', fn (string $url): bool => str_contains($url, 'correlation=entry%3A'.$entry->id))
            ->where('testMailAddresses.0', $admin->email));

    $this->app->forgetScopedInstances();

    $this->actingAs($admin)
        ->get("http://admin.content.test/admin/content/{$news->id}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('mailWave', null));
});

it('stores the full-text switch from the editor', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->announcement()->create(['slug' => 'switch']);

    $this->actingAs($admin)
        ->put("http://admin.content.test/admin/content/{$entry->id}", [
            'type' => 'announcement',
            'title' => 'Switch',
            'slug' => 'switch',
            'audience' => 'everyone',
            'commentsEnabled' => false,
            'urgency' => 'normal',
            'mailFullText' => true,
        ])
        ->assertRedirect();

    expect($entry->refresh()->mail_full_text)->toBeTrue();
});

/**
 * The PUT payload of the editor's save, as `Edit.vue` sends it — the shape
 * `stores the full-text switch from the editor` pins, plus the audience.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function contentAudiencePayload(array $overrides = []): array
{
    return [
        'type' => 'announcement',
        'title' => 'Doors',
        'slug' => 'doors',
        'audience' => 'everyone',
        'commentsEnabled' => false,
        'urgency' => 'normal',
        'mailFullText' => false,
        ...$overrides,
    ];
}

it('stores the notification audience from the editor and shows it again', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->announcement()->create(['slug' => 'doors']);

    $this->actingAs($admin)
        ->put("http://admin.content.test/admin/content/{$entry->id}", contentAudiencePayload([
            'notificationAudience' => 'admitted',
            'eventId' => (string) Str::ulid(),
        ]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($entry->refresh()->notification_audience)->toBe(NotificationAudience::Admitted);

    $this->app->forgetScopedInstances();

    $this->actingAs($admin)
        ->get("http://admin.content.test/admin/content/{$entry->id}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('entry.notificationAudience', 'admitted'));
});

it('offers the editor every notification audience, members first', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->announcement()->create();

    // NotificationAudience::cases() in declaration order.
    $this->actingAs($admin)
        ->get("http://admin.content.test/admin/content/{$entry->id}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('notificationAudiences', ['members', 'registered', 'admitted']));
});

it('refuses an unknown notification audience', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->announcement()->create(['slug' => 'doors']);

    $this->actingAs($admin)
        ->put("http://admin.content.test/admin/content/{$entry->id}", contentAudiencePayload([
            'notificationAudience' => 'everyone-ever',
        ]))
        ->assertInvalid(['notificationAudience']);

    expect($entry->refresh()->notification_audience)->toBe(NotificationAudience::Members);
});

it('answers an event-bound audience without an event with an error under the picker', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->announcement()->create(['slug' => 'doors']);

    $this->actingAs($admin)
        ->put("http://admin.content.test/admin/content/{$entry->id}", contentAudiencePayload([
            'notificationAudience' => 'registered',
        ]))
        ->assertInvalid(['notificationAudience' => 'An event-bound audience needs an event on the announcement.']);

    expect($entry->refresh()->notification_audience)->toBe(NotificationAudience::Members);
});

it('keeps members for a news entry whatever the editor sends', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->create(['type' => ContentType::News, 'slug' => 'doors']);

    $this->actingAs($admin)
        ->put("http://admin.content.test/admin/content/{$entry->id}", contentAudiencePayload([
            'type' => 'news',
            'notificationAudience' => 'registered',
            'eventId' => (string) Str::ulid(),
        ]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($entry->refresh()->notification_audience)->toBe(NotificationAudience::Members);
});

it('limits test sends to ten a minute on their own counter, not the one unnamed throttles share', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->announcement()->create();

    // An unnamed `throttle:10,1` elsewhere (Compliance's verification link)
    // keys by the account alone; a hit there must not eat the test budget.
    $this->actingAs($admin)->get('http://localhost/privacy/request/not-a-token');

    // Ten sends pass, the eleventh within the minute is refused.
    foreach (range(1, 10) as $attempt) {
        $this->actingAs($admin)
            ->post("http://admin.content.test/admin/content/{$entry->id}/test-mail", ['addresses' => ["tester{$attempt}@example.test"]])
            ->assertRedirect();
    }

    $this->actingAs($admin)
        ->post("http://admin.content.test/admin/content/{$entry->id}/test-mail", ['addresses' => ['eleven@example.test']])
        ->assertStatus(429);
});

it('caps test mail at thirty addresses an hour per account, counted by address', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->announcement()->create();

    // Three sends of ten addresses: thirty, the hour's cap. A test mail is
    // urgent and not bulk, so this cap is what keeps test sends from eating
    // the mail quota (ten sends a minute × ten addresses would be 100).
    foreach (range(1, 3) as $send) {
        $this->actingAs($admin)
            ->post("http://admin.content.test/admin/content/{$entry->id}/test-mail", [
                'addresses' => array_map(fn (int $n): string => "tester{$send}-{$n}@example.test", range(1, 10)),
            ])
            ->assertValid();
    }

    // The 31st address within the hour is refused and nothing more is sent.
    $this->actingAs($admin)
        ->post("http://admin.content.test/admin/content/{$entry->id}/test-mail", ['addresses' => ['thirty-one@example.test']])
        ->assertInvalid(['addresses']);

    expect(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(30);
});

it('toasts one address in the singular and warns when no test mail could be sent', function (): void {
    [, $admin] = contentOperator();

    $this->withBrand();
    $entry = ContentEntry::factory()->announcement()->create();

    $this->actingAs($admin)
        ->post("http://admin.content.test/admin/content/{$entry->id}/test-mail", ['addresses' => ['one@example.test']])
        ->assertSessionHas('inertia.flash_data.toast', ['type' => 'success', 'message' => 'Test mail queued for 1 address.']);

    // `.invalid` can never receive mail: SendMessage skips it, nothing is queued.
    $this->actingAs($admin)
        ->post("http://admin.content.test/admin/content/{$entry->id}/test-mail", ['addresses' => ['nobody@pending.invalid']])
        ->assertSessionHas('inertia.flash_data.toast', ['type' => 'warning', 'message' => 'No test mail could be sent; the addresses are refused — see the message log.']);
});

it('shows a brand user only their brand\'s entries', function (): void {
    // #163: the rows, and the brand filter beside them, stop at the brand
    // user's own brand — the operator's other brands are not theirs to see.
    [$operator] = contentOperator();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'bu-a', 'name' => 'Brand A']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'bu-b', 'name' => 'Brand B']);
    ContentEntry::factory()->create(['brand_id' => $a->getKey(), 'title' => 'Mine']);
    ContentEntry::factory()->create(['brand_id' => $b->getKey(), 'title' => 'Theirs']);
    $user = brandConsoleUser($a, ['platform.access-admin', 'content.view-entries']);

    $this->actingAs($user)
        ->get('http://admin.content.test/admin/content?brand=all')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('entries.data', fn ($rows) => collect($rows)->pluck('title')->all() === ['Mine'])
            ->where('brands', fn ($brands) => collect($brands)->pluck('name')->all() === ['Brand A']));
});

it('refuses a brand user creating an entry under a sibling brand', function (): void {
    // #163: `brand_id` names a brand the console user may see, not merely a
    // brand that exists.
    [$operator] = contentOperator();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'vb-a']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'vb-b']);
    $user = brandConsoleUser($a, ['platform.access-admin', 'content.view-entries', 'content.manage-entries']);

    $this->actingAs($user)
        ->from('http://admin.content.test/admin/content')
        ->post('http://admin.content.test/admin/content', ['brand_id' => $b->getKey(), 'type' => 'news', 'title' => 'Leak', 'slug' => 'leak'])
        ->assertSessionHasErrors('brand_id');

    expect(ContentEntry::withoutGlobalScopes()->where('slug', 'leak')->exists())->toBeFalse();
});
