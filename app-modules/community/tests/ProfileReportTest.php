<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Community\Profiles\ProfileFields;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\InteractionReport;

/**
 * #110: a signed-in member reports a profile through Platform's interactions
 * endpoint; the report lands in the one moderation queue with the handle,
 * a link and an excerpt of the fields. The owner never reports their own
 * page, and whoever may not see the page may not report it (404).
 */
it('lets a member report a profile and shows the report in the moderation queue', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    $owner = communityModeratedAccount($brandId, 'wallowner');
    $reporter = communityWallMakeAccount($brandId, 'wallreporter');
    [$operator, $admin] = interactionsConsole($brand);

    $this->actingAs($reporter)
        ->postJson("/interactions/community/profile/{$owner->getKey()}/reports", ['reason' => 'abuse', 'note' => 'Insulting tagline'])
        ->assertNoContent();

    expect(InteractionReport::withoutBrandScope()->where('subject_id', (string) $owner->getKey())->count())->toBe(1);

    $this->actingAs($admin)
        ->get("http://{$operator->admin_host}/admin/moderation?brand={$brandId}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/moderation/Index')
            ->has('rows.data', 1)
            ->where('rows.data.0.module', 'community')
            ->where('rows.data.0.type', 'profile')
            ->where('rows.data.0.id', (string) $owner->getKey())
            ->where('rows.data.0.subjectLabel', '@wallowner')
            ->where('rows.data.0.excerpt', 'Hello there · 🚀 · steam: ada-steam')
            ->where('rows.data.0.reasons', ['abuse']));
});

it('refuses the owner reporting their own profile, and a viewer who may not see it', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    $owner = communityModeratedAccount($brandId, 'wallowner');
    $stranger = User::factory()->create();
    $url = "/interactions/community/profile/{$owner->getKey()}/reports";

    // A guest is turned away by the auth group, a signed-in non-member sees a 404.
    $this->postJson($url, ['reason' => 'spam'])->assertUnauthorized();
    $this->actingAs($stranger)->postJson($url, ['reason' => 'spam'])->assertNotFound();

    // The owner passes `canView` (they are a member) but never reports themselves:
    // `canInteract` also gates the comments they may write on their own wall,
    // so the refusal lives in `Report::onSubject()` via the subject's owner.
    $this->actingAs($owner)->postJson($url, ['reason' => 'spam'])->assertUnprocessable();

    expect(InteractionReport::withoutBrandScope()->count())->toBe(0);
});

it('offers the report button only to a member who is not the owner', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    $owner = communityModeratedAccount($brandId, 'wallowner');
    $member = communityWallMakeAccount($brandId, 'wallreader');

    $this->get('/u/wallowner')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('canReport', false)->where('reportSubjectId', null));

    $this->actingAs($member)->get('/u/wallowner')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canReport', true)
            ->where('reportSubjectId', (string) $owner->getKey()));

    $this->actingAs($owner)->get('/u/wallowner')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('canReport', false)->where('reportSubjectId', null));
});

it('404s a report on a profile the member may not see, and lets the owner report a comment on their own wall', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $brandId = (string) $brand->getKey();
    $member = communityWallMakeAccount($brandId, 'wallreader');
    $eventOnly = communityWallMakeAccount($brandId, 'eventonly', 'event');

    // A member with no shared confirmed event cannot see an `event` profile, so
    // reporting it is a 404, the same answer the page gives.
    $this->actingAs($member)->get('/u/eventonly')->assertNotFound();
    $this->actingAs($member)
        ->postJson("/interactions/community/profile/{$eventOnly->getKey()}/reports", ['reason' => 'spam'])
        ->assertNotFound();

    expect(InteractionReport::withoutBrandScope()->count())->toBe(0);

    // The owner never reports their own page, but a comment somebody left on it
    // is a different target and stays reportable.
    $owner = communityWallMakeAccount($brandId, 'wallowner');
    $commentId = $this->actingAs($member)
        ->postJson("/interactions/community/profile/{$owner->getKey()}/comments", ['body' => 'Rude words'])
        ->assertCreated()->json('id');

    $this->actingAs($owner)
        ->postJson("/interactions/comments/{$commentId}/reports", ['reason' => 'abuse'])
        ->assertNoContent();

    expect(InteractionReport::withoutBrandScope()->where('subject_id', $commentId)->count())->toBe(1);
});

it('quotes a tagline of "0" and skips link values that are not text', function (): void {
    $profile = new CommunityProfile([
        'tagline' => '0',
        'status_emoji' => '',
        'social_links' => ['steam' => 'ada', 'broken' => ['nested'], 'empty' => null],
    ]);

    expect(ProfileFields::excerpt($profile))->toBe('0 · steam: ada');

    $blank = new CommunityProfile(['tagline' => null, 'status_emoji' => '', 'social_links' => []]);

    expect(ProfileFields::excerpt($blank))->toBeNull();
});
