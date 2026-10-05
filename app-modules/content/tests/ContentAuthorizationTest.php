<?php

declare(strict_types=1);

use Konventix\Content\Actions\ArchiveEntry;
use Konventix\Content\Actions\CreateEntry;
use Konventix\Content\Actions\PublishEntry;
use Konventix\Content\Actions\PublishScheduledEntries;
use Konventix\Content\Actions\SendEntryTestMail;
use Konventix\Content\Actions\UnpublishEntry;
use Konventix\Content\Actions\UpdateEntry;
use Konventix\Content\Data\ContentEntryData;
use Konventix\Content\Enums\Audience;
use Konventix\Content\Enums\ContentType;
use Konventix\Content\Enums\NotificationAudience;
use Konventix\Content\Enums\PublicationState;
use Konventix\Content\Models\ContentEntry;
use Konventix\Content\Queries\EditableEntriesQuery;
use Konventix\Content\Queries\EntriesQuery;
use Konventix\Content\Queries\PublicEntriesQuery;
use Konventix\Content\Queries\PublishableEntriesQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0015 for Content (spec Part D): one denial test per Action — refused
 * without the capability, audited, nothing changed — then the row half and the
 * Queries. The console behaviour itself stays pinned by ContentAdminTest and
 * ContentPublishingTest, the reader's by ContentPublicTest.
 */
function contentEntryData(string $slug = 'denied-news'): ContentEntryData
{
    return new ContentEntryData(
        type: ContentType::News,
        title: 'Denied news',
        slug: $slug,
        audience: Audience::Everyone,
        commentsEnabled: false,
        notificationAudience: NotificationAudience::Members,
    );
}

it('refuses CreateEntry without ManageEntries, audited', function (): void {
    $brand = $this->withBrand();

    contentAssertDenied(CreateEntry::class, $brand->id, contentEntryData());

    expect(ContentEntry::withoutBrandScope()->count())->toBe(0);
});

it('refuses UpdateEntry without ManageEntries, audited', function (): void {
    $this->withBrand();
    $entry = ContentEntry::factory()->create(['title' => 'Before', 'slug' => 'before']);

    contentAssertDenied(UpdateEntry::class, $entry, contentEntryData('after'));

    expect($entry->fresh()->title)->toBe('Before');
});

it('refuses PublishEntry without PublishEntries, audited', function (): void {
    $this->withBrand();
    $entry = ContentEntry::factory()->create();

    contentAssertDenied(PublishEntry::class, $entry);

    expect($entry->fresh()->state)->toBe(PublicationState::Draft);
});

it('refuses UnpublishEntry without PublishEntries, audited', function (): void {
    $this->withBrand();
    $entry = ContentEntry::factory()->published()->create();

    contentAssertDenied(UnpublishEntry::class, $entry);

    expect($entry->fresh()->state)->toBe(PublicationState::Published);
});

it('refuses ArchiveEntry without PublishEntries, audited', function (): void {
    $this->withBrand();
    $entry = ContentEntry::factory()->create();

    contentAssertDenied(ArchiveEntry::class, $entry);

    expect($entry->fresh()->state)->toBe(PublicationState::Draft);
});

it('refuses PublishScheduledEntries without PublishEntries, audited', function (): void {
    $this->withBrand();
    $due = ContentEntry::factory()->create(['state' => PublicationState::Scheduled, 'published_at' => now()->subMinute()]);

    contentAssertDenied(PublishScheduledEntries::class);

    expect($due->fresh()->state)->toBe(PublicationState::Scheduled);
});

it('refuses SendEntryTestMail without ManageEntries, audited', function (): void {
    $this->withBrand();
    $entry = ContentEntry::factory()->announcement()->create();

    contentAssertDenied(SendEntryTestMail::class, $entry, ['ada@example.test']);
});

it('lets a person with the capability act only inside a resolved console scope', function (): void {
    $brand = $this->withBrand();
    $entry = ContentEntry::factory()->create(['title' => 'Before', 'slug' => 'before']);
    [$operator, $admin] = contentConsoleOperator($brand);

    // The operator's team is the one the console middleware would set.
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();
    $this->actingAs($admin->fresh());

    // The capability is held, but no console request resolved a scope: refused.
    expect(fn () => app(ActionDispatcher::class)->dispatch(UpdateEntry::class, $entry, contentEntryData('after')))
        ->toThrow(AuthorizationDenied::class);
    expect($entry->fresh()->title)->toBe('Before');

    app(ConsoleScope::class)->resolve($operator, $admin);

    app(ActionDispatcher::class)->dispatch(UpdateEntry::class, $entry, contentEntryData('after'));

    expect($entry->fresh()->slug)->toBe('after');

    // The scheduled sweep has no brand to be scoped to: it is for system actors only.
    expect(fn () => app(ActionDispatcher::class)->dispatch(PublishScheduledEntries::class))
        ->toThrow(AuthorizationDenied::class);
});

it('lets the scheduler dispatch the sweep as a named system actor', function (): void {
    $this->withBrand();
    $due = ContentEntry::factory()->create(['state' => PublicationState::Scheduled, 'published_at' => now()->subMinute()]);

    $promoted = app(ActionDispatcher::class)->as(Actor::system('content:scheduled-publish'))->dispatch(PublishScheduledEntries::class);

    expect($promoted)->toBe(1)
        ->and($due->fresh()->state)->toBe(PublicationState::Published);
});

it('asks every console Query for its own capability', function (): void {
    $this->withBrand();
    $this->actingAs(User::factory()->create());
    $dispatcher = app(ActionDispatcher::class);

    foreach ([EntriesQuery::class, EditableEntriesQuery::class, PublishableEntriesQuery::class] as $query) {
        expect(fn () => $dispatcher->query($query))->toThrow(AuthorizationDenied::class);
    }
});

it('reads live entries for a signed-in person and only open ones for a visitor under the public actor', function (): void {
    $this->withBrand();
    ContentEntry::factory()->published()->create(['slug' => 'open', 'audience' => Audience::Everyone]);
    ContentEntry::factory()->published()->loggedInOnly()->create(['slug' => 'members']);
    ContentEntry::factory()->create(['slug' => 'draft']);

    $visitor = app(ActionDispatcher::class)->as(Actor::system('content:public'));

    expect($visitor->query(PublicEntriesQuery::class)->orderBy('slug')->pluck('slug')->all())->toBe(['open']);

    $this->actingAs(User::factory()->create());

    expect(app(ActionDispatcher::class)->query(PublicEntriesQuery::class)->orderBy('slug')->pluck('slug')->all())->toBe(['members', 'open']);
});

it('does not show a visitor or a signed-in person an entry that is future-dated or another brand\'s', function (): void {
    $brand = $this->withBrand();
    ContentEntry::factory()->published()->create(['slug' => 'open', 'audience' => Audience::Everyone]);
    // Scheduled for later, and (the date alone) published but dated ahead.
    ContentEntry::factory()->create(['slug' => 'scheduled-later', 'state' => PublicationState::Scheduled, 'published_at' => now()->addDay()]);
    ContentEntry::factory()->published()->create(['slug' => 'dated-ahead', 'published_at' => now()->addDay()]);

    $other = $this->withBrand(Brand::factory()->create());
    ContentEntry::factory()->published()->create(['slug' => 'other-brands', 'audience' => Audience::Everyone]);

    $this->withBrand($brand);

    $visitor = app(ActionDispatcher::class)->as(Actor::system('content:public'));
    expect($visitor->query(PublicEntriesQuery::class)->orderBy('slug')->pluck('slug')->all())->toBe(['open']);

    $this->actingAs(User::factory()->create());
    expect(app(ActionDispatcher::class)->query(PublicEntriesQuery::class)->orderBy('slug')->pluck('slug')->all())->toBe(['open']);

    // The other brand's host reads only its own entry, and not this brand's.
    $this->withBrand($other);
    expect(app(ActionDispatcher::class)->query(PublicEntriesQuery::class)->pluck('slug')->all())->toBe(['other-brands']);
});
