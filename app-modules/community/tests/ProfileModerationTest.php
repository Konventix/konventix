<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Community\Actions\HideProfile;
use Konventix\Community\Actions\RequestProfileFieldsReset;
use Konventix\Community\Actions\UnhideProfile;
use Konventix\Community\Events\ProfileFieldsResetRequested;
use Konventix\Community\Gdpr\CommunityGdprHandler;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Community\Profiles\ModerationReach;
use Konventix\Community\Profiles\ProfileAccess;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Platform\Actions\Interactions\ReportSubject;
use Konventix\Platform\Actions\Interactions\ResolveReport;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Enums\ReportResolution;
use Konventix\Platform\Enums\ReportState;
use Konventix\Platform\Interactions\Subjects;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * #110 block: a moderator hides a reported profile through the console's
 * moderation queue (`subject_removed` on a profile). Everyone gets a 404 for
 * the page — the owner included — and the wall goes with it; the owner is
 * told in-app, the audit trail records who and when, a projection replay
 * never unhides, and the console can unblock.
 */
/** The Identity-side membership a moderator's operator reads to know the person (#431). */
function profileModerationKnown(User $user, string $brandId): void
{
    BrandMembership::withoutEvents(static fn () => BrandMembership::query()->forceCreate([
        'user_id' => $user->getKey(),
        'brand_id' => $brandId,
        'first_seen_at' => now(),
    ]));
}

function profileModerationMember(User $owner, string $brandId): CommunityMember
{
    return CommunityMember::withoutBrandScope()
        ->where('user_id', (string) $owner->getKey())
        ->where('brand_id', $brandId)
        ->sole();
}

function profileModerationReported(object $test, string $brandId, string $username = 'wallowner'): array
{
    $owner = communityModeratedAccount($brandId, $username);
    $reporter = communityWallMakeAccount($brandId, 'wallreporter');

    app(ReportSubject::class)->handle(
        app(Subjects::class)->resolve('community', 'profile', (string) $owner->getKey(), $reporter),
        $reporter,
        ReportReason::Abuse,
        null,
    );

    return [$owner, $reporter];
}

it('blocks a reported profile for everyone including the owner, and tells the owner why', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    [$owner] = profileModerationReported($this, $brandId);
    $viewer = communityWallMakeAccount($brandId, 'wallviewer');
    [$operator, $admin] = interactionsConsole($brand);

    $this->actingAs($admin)
        ->post("http://{$operator->admin_host}/admin/moderation/targets/community/profile/{$owner->getKey()}", [
            'brand_id' => $brandId,
            'decision' => 'upheld',
            'resolution' => 'subject_removed',
            'reason' => 'Insulting tagline',
        ])
        ->assertRedirect();

    $member = profileModerationMember($owner, $brandId);
    expect($member->hidden_at)->not->toBeNull()
        ->and($member->hidden_by_user_id)->toBe((string) $admin->getKey())
        ->and($member->hidden_reason)->toBe('Insulting tagline');

    // Public, member and owner views are all a 404 — and so is the wall.
    auth()->logout();
    $this->get('/u/wallowner')->assertNotFound();
    $this->actingAs($viewer)->get('/u/wallowner')->assertNotFound();
    $this->actingAs($owner)->get('/u/wallowner')->assertNotFound();
    $this->actingAs($viewer)->getJson("/interactions/community/profile/{$owner->getKey()}/comments")->assertNotFound();

    $notice = InboxNotification::withoutBrandScope()->where('recipient_id', (string) $owner->getKey())->sole();
    expect($notice->topic_key)->toBe('community.profile-moderated')
        ->and($notice->title)->toBeIn(['Your profile has been blocked', 'Dein Profil wurde gesperrt'])
        ->and($notice->body)->toContain('Insulting tagline');

    $audit = DB::table('audit_log_entries')->where('action', 'community.profile.hidden')->sole();
    expect($audit->actor_user_id)->toBe((string) $admin->getKey())
        ->and($audit->subject_id)->toBe((string) $owner->getKey())
        ->and($audit->brand_id)->toBe($brandId);
});

it('keeps a blocked profile blocked when Identity replays the projections', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    $owner = communityModeratedAccount($brandId, 'wallowner');

    app(ActionDispatcher::class)->as(Actor::system('test'))
        ->dispatch(HideProfile::class, (string) $owner->getKey(), $brandId, 'Reason', (string) User::factory()->create()->getKey());

    // The events the projections normally handle, replayed: the profile and
    // the brand membership (whose projection owns the member row).
    event(communityWallProfileUpdatedFor((string) $owner->getKey(), 'wallowner', 'public'));
    event(communityWallMembershipFor((string) $owner->getKey(), $brandId));

    expect(CommunityMember::withoutBrandScope()->where('user_id', (string) $owner->getKey())->where('brand_id', $brandId)->sole()->hidden_at)->not->toBeNull();
    $this->get('/u/wallowner')->assertNotFound();
});

it('blocks once: a second block neither rewrites who did it nor notifies again', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    $owner = communityModeratedAccount($brandId, 'wallowner');
    $first = (string) User::factory()->create()->getKey();
    $dispatcher = app(ActionDispatcher::class)->as(Actor::system('test'));

    $dispatcher->dispatch(HideProfile::class, (string) $owner->getKey(), $brandId, 'First reason', $first);
    $dispatcher->dispatch(HideProfile::class, (string) $owner->getKey(), $brandId, 'Second reason', (string) User::factory()->create()->getKey());

    $member = profileModerationMember($owner, $brandId);
    expect($member->hidden_by_user_id)->toBe($first)
        ->and($member->hidden_reason)->toBe('First reason')
        ->and(InboxNotification::withoutBrandScope()->where('recipient_id', (string) $owner->getKey())->count())->toBe(1)
        ->and(DB::table('audit_log_entries')->where('action', 'community.profile.hidden')->count())->toBe(1);
});

it('offers "Block profile" on the queue row of a reported profile', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    profileModerationReported($this, $brandId);
    [$operator, $admin] = interactionsConsole($brand);

    $this->actingAs($admin)
        ->get("http://{$operator->admin_host}/admin/moderation?brand={$brandId}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('rows.data.0.removable', true)
            ->where('rows.data.0.removeLabel', 'Block profile'));
});

it('refuses moderation to an actor without the capability and audits the denial', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    $owner = communityModeratedAccount($brandId, 'wallowner');
    $plain = User::factory()->create();
    $dispatcher = app(ActionDispatcher::class)->as(Actor::fromPrincipal($plain));

    expect(fn () => $dispatcher->dispatch(HideProfile::class, (string) $owner->getKey(), $brandId, 'x', (string) $plain->getKey()))
        ->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(UnhideProfile::class, (string) $owner->getKey(), $brandId, (string) $plain->getKey()))
        ->toThrow(AuthorizationDenied::class);

    expect(profileModerationMember($owner, $brandId)->hidden_at)->toBeNull()
        ->and(DB::table('audit_log_entries')->where('action', 'authorization.denied')->exists())->toBeTrue();
});

it('lets the console list blocked profiles and unblock one', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    $owner = communityModeratedAccount($brandId, 'wallowner');
    app(ActionDispatcher::class)->as(Actor::system('test'))
        ->dispatch(HideProfile::class, (string) $owner->getKey(), $brandId, 'Reason', (string) User::factory()->create()->getKey());
    [$operator, $admin] = interactionsConsole($brand);
    [, $editor] = interactionsConsole($brand, ['platform.access-admin'], 'admin.interactions.test');

    $this->actingAs($admin)
        ->get("http://{$operator->admin_host}/admin/community/profiles")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/community/Profiles')
            ->has('profiles.data', 1)
            ->where('profiles.data.0.username', 'wallowner')
            ->where('profiles.data.0.brandId', $brandId)
            ->where('profiles.data.0.hiddenReason', 'Reason'));

    $unhide = "http://{$operator->admin_host}/admin/community/profiles/{$brandId}/{$owner->getKey()}/hidden";

    // Without the moderation capability: 403 for both the list and the write.
    $this->actingAs($editor)->get("http://{$operator->admin_host}/admin/community/profiles")->assertForbidden();
    $this->actingAs($editor)->delete($unhide)->assertForbidden();
    expect(profileModerationMember($owner, $brandId)->hidden_at)->not->toBeNull();

    // A brand outside the console scope is refused too (the row check).
    $this->actingAs($admin)->delete("http://{$operator->admin_host}/admin/community/profiles/".(string) Str::ulid()."/{$owner->getKey()}/hidden")->assertForbidden();
    expect(profileModerationMember($owner, $brandId)->hidden_at)->not->toBeNull();

    $this->actingAs($admin)->delete($unhide)->assertRedirect();

    $member = profileModerationMember($owner, $brandId);
    expect($member->hidden_at)->toBeNull()
        ->and($member->hidden_by_user_id)->toBeNull()
        ->and($member->hidden_reason)->toBeNull()
        ->and(DB::table('audit_log_entries')->where('action', 'community.profile.unhidden')->sole()->actor_user_id)->toBe((string) $admin->getKey());
});

it('exports the block and forgets the moderator when the moderator is erased', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    $owner = communityModeratedAccount($brandId, 'wallowner');
    $moderator = User::factory()->create();
    app(ActionDispatcher::class)->as(Actor::system('test'))
        ->dispatch(HideProfile::class, (string) $owner->getKey(), $brandId, 'Reason', (string) $moderator->getKey());

    $handler = app(CommunityGdprHandler::class);
    $export = $handler->exportFor(SubjectRef::forUser((string) $owner->getKey()));
    expect($export['memberships'][0]['hidden_reason'])->toBe('Reason')
        ->and($export['memberships'][0]['hidden_at'])->not->toBeNull();

    $handler->delete(SubjectRef::forUser((string) $moderator->getKey()), DeletionMode::Erase);

    $member = profileModerationMember($owner, $brandId);
    expect($member->hidden_by_user_id)->toBeNull()
        ->and($member->hidden_at)->not->toBeNull();
});

it('blocks on one brand only: hidden on brand A, still visible on brand B', function (): void {
    $brandA = $this->withBrand();
    $this->activateModule('community', $brandA);
    $brandB = Brand::factory()->create();
    $this->activateModule('community', $brandB);
    $idA = (string) $brandA->getKey();
    $idB = (string) $brandB->getKey();
    $owner = communityModeratedAccount($idA, 'wallowner');
    // The same person is a member of brand B too.
    event(communityWallMembershipFor((string) $owner->getKey(), $idB));
    $moderator = (string) User::factory()->create()->getKey();

    app(ActionDispatcher::class)->as(Actor::system('test'))
        ->dispatch(HideProfile::class, (string) $owner->getKey(), $idA, 'Insulting tagline', $moderator);

    expect(profileModerationMember($owner, $idA)->hidden_at)->not->toBeNull()
        ->and(profileModerationMember($owner, $idB)->hidden_at)->toBeNull();

    $access = fn (Brand $brand) => app(BrandContext::class)->withBrand($brand, fn () => app(ProfileAccess::class)->resolve('wallowner', null));
    expect($access($brandA))->toBeNull()
        ->and($access($brandB))->not->toBeNull();

    // The notice and the audit entry name the brand the block was made on, and
    // an unblock on brand B changes nothing on brand A.
    expect(DB::table('audit_log_entries')->where('action', 'community.profile.hidden')->sole()->brand_id)->toBe($idA);
    app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(UnhideProfile::class, (string) $owner->getKey(), $idB, $moderator);
    expect(profileModerationMember($owner, $idA)->hidden_at)->not->toBeNull();
});

it('resets the chosen profile fields through Identity and keeps the rest', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    [$owner] = profileModerationReported($this, $brandId);
    profileModerationKnown($owner, $brandId);
    [$operator, $admin] = interactionsConsole($brand);

    $this->actingAs($admin)
        ->post("http://{$operator->admin_host}/admin/moderation/targets/community/profile/{$owner->getKey()}", [
            'brand_id' => $brandId,
            'decision' => 'upheld',
            'resolution' => 'fields_reset',
            'reason' => 'Please keep it friendly',
            'fields' => ['tagline', 'status_emoji'],
        ])
        ->assertRedirect();

    $owner->refresh();
    expect($owner->tagline)->toBeNull()
        ->and($owner->status_emoji)->toBeNull()
        ->and($owner->social_links)->toBe(['steam' => 'ada-steam']);

    // Identity's own event converged Community's projection; the page is not blocked.
    $profile = CommunityProfile::query()->findOrFail($owner->getKey());
    expect($profile->tagline)->toBeNull()
        ->and($profile->status_emoji)->toBeNull()
        ->and($profile->social_links)->toBe(['steam' => 'ada-steam'])
        ->and(profileModerationMember($owner, $brandId)->hidden_at)->toBeNull();

    $notice = InboxNotification::withoutBrandScope()->where('recipient_id', (string) $owner->getKey())->sole();
    expect($notice->topic_key)->toBe('community.profile-moderated')
        ->and($notice->body)->toContain('Please keep it friendly')
        ->and($notice->body)->toMatch('/Tagline|Motto/');

    // The audit names the fields and never their values.
    $audit = DB::table('audit_log_entries')->where('action', 'community.profile.fields-reset')->sole();
    expect($audit->actor_user_id)->toBe((string) $admin->getKey())
        ->and(json_decode($audit->context, true))->toMatchArray(['fields' => 'tagline,status_emoji'])
        ->and($audit->context)->not->toContain('Hello there');
});

it('lists the resettable fields on the queue row of a profile report', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    profileModerationReported($this, $brandId);
    [$operator, $admin] = interactionsConsole($brand);

    $this->actingAs($admin)
        ->get("http://{$operator->admin_host}/admin/moderation?brand={$brandId}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('rows.data.0.resettableFields', 5)
            ->where('rows.data.0.resettableFields.tagline', 'Tagline'));
});

it('emits the contract event once and refuses an unknown field or a plain actor', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    $owner = communityModeratedAccount($brandId, 'wallowner');
    $moderator = (string) User::factory()->create()->getKey();
    Event::fake([ProfileFieldsResetRequested::class]);

    app(ActionDispatcher::class)->as(Actor::system('test'))
        ->dispatch(RequestProfileFieldsReset::class, (string) $owner->getKey(), $brandId, ['banner', 'password'], 'Reason', $moderator);

    // Only vocabulary fields travel; `password` never does.
    Event::assertDispatched(ProfileFieldsResetRequested::class, fn (ProfileFieldsResetRequested $event): bool => $event->userId === (string) $owner->getKey()
        && $event->brandId === $brandId
        && $event->fields === ['banner']
        && $event->moderatorUserId === $moderator);

    expect(fn () => app(ActionDispatcher::class)->as(Actor::system('test'))
        ->dispatch(RequestProfileFieldsReset::class, (string) $owner->getKey(), $brandId, ['password'], 'Reason', $moderator))
        ->toThrow(InvalidArgumentException::class);

    $plain = User::factory()->create();
    expect(fn () => app(ActionDispatcher::class)->as(Actor::fromPrincipal($plain))
        ->dispatch(RequestProfileFieldsReset::class, (string) $owner->getKey(), $brandId, ['banner'], 'Reason', (string) $plain->getKey()))
        ->toThrow(AuthorizationDenied::class);
});

it('keeps a real second brand out of the console reach: no listing, no unblock', function (): void {
    $brandA = $this->withBrand();
    $this->activateModule('community', $brandA);
    // A brand of another operator: outside every console scope of operator A.
    $brandB = Brand::factory()->for(Operator::factory()->create())->create();
    $this->activateModule('community', $brandB);
    $idA = (string) $brandA->getKey();
    $idB = (string) $brandB->getKey();
    expect($brandB->operator_id)->not->toBe($brandA->operator_id);

    $ownerA = communityModeratedAccount($idA, 'ownera');
    $ownerB = communityWallMakeAccount($idB, 'ownerb');
    $moderator = (string) User::factory()->create()->getKey();
    $system = app(ActionDispatcher::class)->as(Actor::system('test'));
    $system->dispatch(HideProfile::class, (string) $ownerA->getKey(), $idA, 'Reason A', $moderator);
    $system->dispatch(HideProfile::class, (string) $ownerB->getKey(), $idB, 'Reason B', $moderator);
    [$operator, $admin] = interactionsConsole($brandA);

    // The list holds brand A's block only.
    $this->actingAs($admin)
        ->get("http://{$operator->admin_host}/admin/community/profiles")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('profiles.data', 1)
            ->where('profiles.data.0.brandId', $idA));

    // And a real block on brand B is refused to this moderator, the row untouched.
    $this->actingAs($admin)
        ->delete("http://{$operator->admin_host}/admin/community/profiles/{$idB}/{$ownerB->getKey()}/hidden")
        ->assertForbidden();

    expect(profileModerationMember($ownerB, $idB)->hidden_at)->not->toBeNull();
});

it('fails closed when no console scope is resolved for a non-system caller', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    $owner = communityModeratedAccount($brandId, 'wallowner');
    $moderator = User::factory()->create();

    expect(app(ModerationReach::class)->brandIds())->toBeNull()
        ->and(app(ModerationReach::class)->allows($brandId))->toBeFalse();

    // A system actor (the report resolution) still lifts a block; a plain actor does not.
    app(ActionDispatcher::class)->as(Actor::system('test'))
        ->dispatch(HideProfile::class, (string) $owner->getKey(), $brandId, 'Reason', (string) $moderator->getKey());
    $lift = fn (Actor $actor) => app(ActionDispatcher::class)->as($actor)
        ->dispatch(UnhideProfile::class, (string) $owner->getKey(), $brandId, (string) $moderator->getKey());

    expect(fn () => $lift(Actor::fromPrincipal($moderator)))->toThrow(AuthorizationDenied::class)
        ->and(profileModerationMember($owner, $brandId)->hidden_at)->not->toBeNull()
        ->and($lift(Actor::system('test')))->toBeTrue();
});

it('refuses a reset of a field outside the vocabulary over HTTP with a 422', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    [$owner] = profileModerationReported($this, $brandId);
    [$operator, $admin] = interactionsConsole($brand);

    $this->actingAs($admin)
        ->postJson("http://{$operator->admin_host}/admin/moderation/targets/community/profile/{$owner->getKey()}", [
            'brand_id' => $brandId,
            'decision' => 'upheld',
            'resolution' => 'fields_reset',
            'reason' => 'Nope',
            'fields' => ['username'],
        ])
        ->assertUnprocessable();

    expect($owner->refresh()->username)->toBe('wallowner')
        ->and($owner->tagline)->toBe('Hello there')
        ->and(InboxNotification::withoutBrandScope()->where('recipient_id', (string) $owner->getKey())->count())->toBe(0);
});

it('clears an account-wide field on every brand but only tells about what was reset on this one', function (): void {
    $brandA = $this->withBrand();
    $this->activateModule('community', $brandA);
    $brandB = Brand::factory()->create();
    $this->activateModule('community', $brandB);
    $idA = (string) $brandA->getKey();
    $idB = (string) $brandB->getKey();
    $owner = communityModeratedAccount($idA, 'wallowner');
    event(communityWallMembershipFor((string) $owner->getKey(), $idB));
    profileModerationKnown($owner, $idA);
    $moderator = (string) User::factory()->create()->getKey();

    app(ActionDispatcher::class)->as(Actor::system('test'))
        ->dispatch(RequestProfileFieldsReset::class, (string) $owner->getKey(), $idA, ['tagline'], 'Reason', $moderator);

    // The tagline is the account's: brand B reads it cleared too.
    // (The reset event carries the account's real visibility, `internal`, so a member of B reads it.)
    $viewerB = communityWallMakeAccount($idB, 'viewerb');
    $onB = app(BrandContext::class)->withBrand($brandB, fn () => app(ProfileAccess::class)->resolve('wallowner', $viewerB));
    expect($onB)->not->toBeNull()
        ->and($onB['profile']->tagline)->toBeNull()
        ->and($onB['profile']->status_emoji)->toBe('🚀');
});

it('names only the fields that were reset: an image field without a membership on the brand is left out', function (): void {
    $brandA = $this->withBrand();
    $this->activateModule('community', $brandA);
    $brandB = Brand::factory()->create(['operator_id' => $brandA->operator_id]);
    $this->activateModule('community', $brandB);
    $idA = (string) $brandA->getKey();
    $idB = (string) $brandB->getKey();
    $owner = communityModeratedAccount($idA, 'wallowner');
    profileModerationKnown($owner, $idA);
    $moderator = (string) User::factory()->create()->getKey();
    $system = app(ActionDispatcher::class)->as(Actor::system('test'));

    // The person has no membership on brand B: the banner there is nothing to reset.
    $system->dispatch(RequestProfileFieldsReset::class, (string) $owner->getKey(), $idB, ['tagline', 'banner'], 'Reason', $moderator);

    $notice = InboxNotification::withoutBrandScope()->where('recipient_id', (string) $owner->getKey())->sole();
    expect($notice->body)->toMatch('/Tagline|Motto/')
        ->and($notice->body)->not->toMatch('/Banner/');

    // Nothing but a banner and no membership: nothing happened, nobody is told.
    InboxNotification::withoutBrandScope()->delete();
    $system->dispatch(RequestProfileFieldsReset::class, (string) $owner->getKey(), $idB, ['banner'], 'Reason', $moderator);

    expect(InboxNotification::withoutBrandScope()->where('recipient_id', (string) $owner->getKey())->count())->toBe(0);
});

it('tells the owner even when Identity\'s listener throws', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    $owner = communityModeratedAccount($brandId, 'wallowner');
    profileModerationKnown($owner, $brandId);
    Event::listen(ProfileFieldsResetRequested::class, function (): void {
        throw new RuntimeException('Identity is down');
    });

    try {
        app(ActionDispatcher::class)->as(Actor::system('test'))
            ->dispatch(RequestProfileFieldsReset::class, (string) $owner->getKey(), $brandId, ['tagline'], 'Reason', (string) User::factory()->create()->getKey());
    } catch (RuntimeException) {
        // The failure is Identity's to report; the notice is what this test is about.
    }

    expect(InboxNotification::withoutBrandScope()->where('recipient_id', (string) $owner->getKey())->count())->toBe(1);
});

it('refuses a console moderator a block or a field reset on a brand outside their reach', function (): void {
    $brandA = $this->withBrand();
    $this->activateModule('community', $brandA);
    $brandB = Brand::factory()->for(Operator::factory()->create())->create();
    $this->activateModule('community', $brandB);
    $idB = (string) $brandB->getKey();
    $ownerB = communityWallMakeAccount($idB, 'ownerb');
    [$operator, $admin] = interactionsConsole($brandA);

    // The row rule alone, with the moderator's console scope resolved on operator A.
    app(ConsoleScope::class)->resolve($operator, $admin);
    $actor = Actor::fromPrincipal($admin);

    expect((new HideProfile)->authorize($actor, (string) $ownerB->getKey(), $idB, 'Reason', (string) $admin->getKey()))->toBeFalse()
        ->and((new RequestProfileFieldsReset)->authorize($actor, (string) $ownerB->getKey(), $idB, ['tagline'], 'Reason', (string) $admin->getKey()))->toBeFalse()
        ->and((new HideProfile)->authorize($actor, (string) $ownerB->getKey(), (string) $brandA->getKey(), 'Reason', (string) $admin->getKey()))->toBeTrue()
        ->and((new HideProfile)->authorize(Actor::system('test'), (string) $ownerB->getKey(), $idB, 'Reason', (string) $admin->getKey()))->toBeTrue();
});

it('does not clear the account columns of a person the moderator\'s operator does not know', function (): void {
    $brandA = $this->withBrand();
    $this->activateModule('community', $brandA);
    $brandB = Brand::factory()->for(Operator::factory()->create())->create();
    $this->activateModule('community', $brandB);
    $idA = (string) $brandA->getKey();
    $idB = (string) $brandB->getKey();
    // Known to operator B only.
    $owner = communityWallMakeAccount($idB, 'outsider');
    $owner->forceFill(['tagline' => 'Keep me'])->save();
    profileModerationKnown($owner, $idB);
    $moderator = (string) User::factory()->create()->getKey();

    app(ActionDispatcher::class)->as(Actor::system('test'))
        ->dispatch(RequestProfileFieldsReset::class, (string) $owner->getKey(), $idA, ['tagline'], 'Reason', $moderator);

    expect(User::query()->findOrFail($owner->getKey())->tagline)->toBe('Keep me')
        ->and(InboxNotification::withoutBrandScope()->where('recipient_id', (string) $owner->getKey())->count())->toBe(0);
});

it('tells the moderator which fields were left alone for a person unknown to their operator', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    $owner = communityModeratedAccount($brandId, 'wallowner');
    $system = app(ActionDispatcher::class)->as(Actor::system('test'));

    // Not a member of the operator's brands (Identity's source): nothing is reset, and the caller hears so.
    expect($system->dispatch(RequestProfileFieldsReset::class, (string) $owner->getKey(), $brandId, ['tagline'], 'Reason', (string) User::factory()->create()->getKey()))
        ->toBe(['tagline']);

    profileModerationKnown($owner, $brandId);

    expect($system->dispatch(RequestProfileFieldsReset::class, (string) $owner->getKey(), $brandId, ['tagline'], 'Reason', (string) User::factory()->create()->getKey()))
        ->toBe([]);
});

it('lets a brand-role moderator reset the account columns of a person known to a sibling brand of their operator', function (): void {
    $brandA = $this->withBrand();
    $this->activateModule('community', $brandA);
    $brandB = Brand::factory()->for(Operator::query()->findOrFail($brandA->operator_id))->create();
    $idA = (string) $brandA->getKey();
    $idB = (string) $brandB->getKey();
    [$owner] = profileModerationReported($this, $idA);
    // Known to the operator through brand B only.
    profileModerationKnown($owner, $idB);

    $operator = Operator::query()->findOrFail($brandA->operator_id);
    $operator->forceFill(['admin_host' => 'admin.siblings.test'])->save();
    $moderator = brandConsoleUser($brandA, ['platform.access-admin', 'platform.moderate-interactions']);

    $this->actingAs($moderator)
        ->post("http://admin.siblings.test/admin/moderation/targets/community/profile/{$owner->getKey()}", [
            'brand_id' => $idA,
            'decision' => 'upheld',
            'resolution' => 'fields_reset',
            'reason' => 'Please keep it friendly',
            'fields' => ['tagline'],
        ])
        ->assertRedirect();

    expect($owner->refresh()->tagline)->toBeNull();
});

it('lets the console block a profile directly with a required reason, with the effects of a reported block, and refuses without the capability', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    $owner = communityModeratedAccount($brandId, 'wallowner');
    [$operator, $admin] = interactionsConsole($brand);
    [, $editor] = interactionsConsole($brand, ['platform.access-admin'], 'admin.interactions.test');
    $url = "http://{$operator->admin_host}/admin/community/profiles/{$brandId}";

    // The reason and the handle are required, and an unknown handle is a field error.
    $this->actingAs($admin)->post($url, ['username' => 'wallowner'])->assertSessionHasErrors('reason');
    $this->actingAs($admin)->post($url, ['username' => 'nobody', 'reason' => 'x'])->assertSessionHasErrors('username');
    expect(profileModerationMember($owner, $brandId)->hidden_at)->toBeNull();

    $this->actingAs($editor)->post($url, ['username' => 'wallowner', 'reason' => 'Abuse'])->assertForbidden();
    expect(profileModerationMember($owner, $brandId)->hidden_at)->toBeNull();

    $this->actingAs($admin)->post($url, ['username' => 'WallOwner', 'reason' => 'Abuse'])->assertRedirect();

    $member = profileModerationMember($owner, $brandId);
    expect($member->hidden_reason)->toBe('Abuse')
        ->and($member->hidden_by_user_id)->toBe((string) $admin->getKey())
        // The same gate a reported block closes: the page is gone for everyone.
        ->and(app(ProfileAccess::class)->resolveById((string) $owner->getKey(), $owner))->toBeNull()
        ->and(InboxNotification::withoutBrandScope()->where('recipient_id', (string) $owner->getKey())->where('topic_key', 'community.profile-moderated')->exists())->toBeTrue()
        ->and(DB::table('audit_log_entries')->where('action', 'community.profile.hidden')->exists())->toBeTrue();

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/community/profiles")
        ->assertInertia(fn (AssertableInertia $page) => $page->has('brands', 1)->where('profiles.data.0.hiddenReason', 'Abuse'));
});

it('blocks a reported profile and resets its fields with no moderator named, as a token decision does (#741)', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    [$owner] = profileModerationReported($this, $brandId);
    profileModerationKnown($owner, $brandId);
    $dispatcher = app(ActionDispatcher::class)->as(Actor::system('test:token-decision'));

    $dispatcher->dispatch(ResolveReport::class, $brandId, 'community', 'profile', (string) $owner->getKey(), ReportState::Upheld, ReportResolution::FieldsReset, null, 'Friendly, please', ['tagline']);

    $audit = DB::table('audit_log_entries')->where('action', 'community.profile.fields-reset')->sole();
    expect($audit->actor_user_id)->toBeNull()->and(json_decode($audit->context, true))->toMatchArray(['fields' => 'tagline']);

    $second = communityWallMakeAccount($brandId, 'second');
    app(ReportSubject::class)->handle(app(Subjects::class)->resolve('community', 'profile', (string) $owner->getKey(), $second), $second, ReportReason::Spam, null);
    $dispatcher->dispatch(ResolveReport::class, $brandId, 'community', 'profile', (string) $owner->getKey(), ReportState::Upheld, ReportResolution::SubjectRemoved, null, 'Spam');

    $member = profileModerationMember($owner, $brandId);
    expect($member->hidden_at)->not->toBeNull()
        ->and($member->hidden_by_user_id)->toBeNull()
        ->and($member->hidden_reason)->toBe('Spam')
        ->and(DB::table('audit_log_entries')->where('action', 'platform.interactions.report-resolved')->whereNull('actor_user_id')->count())->toBe(2);
});
