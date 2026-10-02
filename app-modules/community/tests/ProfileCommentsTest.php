<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;

/**
 * The profile wall on Platform's interactions service (ADR-0076).
 *
 * Comments stay internal-scope under every visibility (ADR-0052 §2):
 * `ProfileSubjectType` lets only a signed-in member of the brand read or
 * write, so a guest or a signed-in non-member gets a 404 even on a `public`
 * profile, where the page itself renders for them without the thread.
 *
 * Accounts are arranged by emitting Identity events (`communityWallMakeAccount`),
 * never by inserting read-model rows directly.
 */
it('lets a member comment on a wall through the interactions endpoint and the owner delete it', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $owner = communityWallMakeAccount((string) $brand->getKey(), 'wallowner');
    $member = communityWallMakeAccount((string) $brand->getKey(), 'wallwriter');
    $id = (string) $owner->getKey();

    $created = $this->actingAs($member)->postJson("/interactions/community/profile/{$id}/comments", ['body' => 'Hey'])
        ->assertCreated()->json();

    $this->actingAs($member)->get('/u/wallowner')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('comments.total', 1)
            ->where('comments.comments.0.body', 'Hey')
            ->where('comments.comments.0.authorHandle', 'wallwriter')
            ->where('comments.comments.0.isMine', true)
            ->where('commentSubjectId', $id));

    $this->actingAs($owner)->deleteJson("/interactions/comments/{$created['id']}")->assertNoContent();
});

it('shows no comments to a guest on a public wall and 404s their read', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $owner = communityWallMakeAccount((string) $brand->getKey(), 'publicwall', 'public');

    $this->get("/u/{$owner->username}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('comments', null)
        ->where('commentSubjectId', null));
    $this->getJson("/interactions/community/profile/{$owner->getKey()}/comments")->assertNotFound();
});

it('404s a signed-in non-member on a public wall, on the page props and on a write', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $owner = communityWallMakeAccount((string) $brand->getKey(), 'publicwall', 'public');
    $stranger = User::factory()->create();

    $this->actingAs($stranger)->get('/u/publicwall')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('comments', null));

    $this->actingAs($stranger)->postJson("/interactions/community/profile/{$owner->getKey()}/comments", ['body' => 'Hello?'])
        ->assertNotFound();

    expect(DB::table('interaction_comments')->count())->toBe(0);
});
