<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Models\Gallery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\StaticPage;

it('never lets one visitor see what another is shown through the shared block cache', function (): void {
    Storage::fake('media');
    $brand = $this->withBrand();
    $this->activateModule('gallery', $brand);
    $members = Gallery::factory()->published()->visibility(GalleryVisibility::Members)->create(['slug' => 'members']);
    galleryReadyImage($members);
    StaticPage::factory()->published()->create([
        'slug' => 'about',
        'blocks' => [
            ['type' => 'text', 'data' => ['heading' => null, 'body' => 'shared']],
            ['type' => 'gallery-slider', 'data' => ['galleryId' => $members->id, 'autoplay' => false, 'intervalSeconds' => 6, 'showCaptions' => true, 'showGalleryLink' => true]],
        ],
    ]);
    $ada = User::factory()->create();
    $bob = User::factory()->create();

    $found = function (?User $viewer) {
        app()->forgetScopedInstances();
        $viewer === null ? auth()->logout() : $this->actingAs($viewer);
        $result = null;
        $this->get('/pages/about')->assertOk()->assertInertia(function (AssertableInertia $page) use (&$result): void {
            $blocks = $page->toArray()['props']['blocks'];
            $result = [$blocks[0]['props']['body'], $blocks[1]['props']['found']];
        });

        return $result;
    };

    // Member first: its resolved slider must not reach the guest that follows.
    expect($found($ada))->toBe(['shared', true])
        ->and($found(null))->toBe(['shared', false])
        ->and($found($bob))->toBe(['shared', true]);
});
