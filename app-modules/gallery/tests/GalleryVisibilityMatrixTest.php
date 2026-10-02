<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Konventix\Admission\Models\Admission;
use Konventix\Event\Models\Event;
use Konventix\Gallery\Blocks\GalleriesBlock;
use Konventix\Gallery\Blocks\GallerySliderBlock;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Models\Gallery;
use Konventix\Identity\Models\User;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\ShiftRole;

/**
 * D-GAL-02 across every surface. "Other brand's user" is a signed-in person
 * whose registration is for another brand's event: a member here (signing
 * in on this host makes one), never an event participant.
 */
dataset('gallery viewers', [
    'guest' => ['guest', ['public' => true, 'members' => false, 'event' => false]],
    'member' => ['member', ['public' => true, 'members' => true, 'event' => false]],
    'registrant' => ['registrant', ['public' => true, 'members' => true, 'event' => true]],
    'ticket holder' => ['holder', ['public' => true, 'members' => true, 'event' => true]],
    'crew (accepted)' => ['crew-accepted', ['public' => true, 'members' => true, 'event' => true]],
    'crew (completed)' => ['crew-completed', ['public' => true, 'members' => true, 'event' => true]],
    // Not (or no longer) on the crew: an unanswered offer, a declined or a released shift is no membership.
    'crew (offered)' => ['crew-offered', ['public' => true, 'members' => true, 'event' => false]],
    'crew (declined)' => ['crew-declined', ['public' => true, 'members' => true, 'event' => false]],
    'crew (released)' => ['crew-released', ['public' => true, 'members' => true, 'event' => false]],
    'other brand\'s user' => ['foreigner', ['public' => true, 'members' => true, 'event' => false]],
]);

it('lets exactly the right people see each gallery on every surface', function (string $who, array $expected): void {
    Storage::fake('media');
    $brand = $this->withBrand();
    $this->activateModule('gallery', $brand);
    $event = Event::factory()->published()->create(['slug' => 'matrix-fest', 'starts_at' => '2026-11-20 10:00:00', 'ends_at' => '2026-11-22 18:00:00', 'timezone' => 'UTC']);
    galleryProjectEvent($brand, $event);
    $type = RegistrationType::factory()->create(['event_id' => $event->getKey()]);
    $viewer = $who === 'guest' ? null : User::factory()->create();

    match ($who) {
        'registrant' => Registration::factory()->forType($type)->forRegistrant((string) $viewer->getKey())->confirmed()->create(),
        'holder' => Admission::factory()->assigned((string) $viewer->getKey())->create(['event_id' => $event->getKey()]),
        'crew-accepted', 'crew-completed', 'crew-offered', 'crew-declined', 'crew-released' => Assignment::factory()->create([
            'shift_role_id' => ShiftRole::factory()->forShift(Shift::factory()->create(['event_id' => $event->getKey()]))->create()->id,
            'user_id' => (string) $viewer->getKey(),
            'state' => AssignmentState::from(substr($who, 5)),
        ]),
        // Confirmed for another event: EventAudience answers per event, so the brand of that event does not matter.
        'foreigner' => Registration::factory()->forRegistrant((string) $viewer->getKey())->confirmed()->create(),
        default => null,
    };

    $this->travelTo(CarbonImmutable::parse('2026-11-23 12:00:00', 'UTC'));

    foreach (['public' => GalleryVisibility::Public, 'members' => GalleryVisibility::Members, 'event' => GalleryVisibility::Event] as $key => $visibility) {
        $gallery = Gallery::factory()->published()->visibility($visibility)->forEvent($event->getKey())->create(['slug' => "matrix-{$key}"]);
        $image = galleryReadyImage($gallery);
        $see = $expected[$key];
        $as = fn () => $viewer === null ? $this : $this->actingAs($viewer);

        $as()->get("/gallery/matrix-{$key}")->assertStatus($see ? 200 : 404);
        $as()->get("/gallery/matrix-{$key}/{$image->id}")->assertStatus($see ? 200 : 404);
        $as()->get("/gallery/media/{$image->id}/thumb")->assertStatus($see ? 200 : 404);
        $as()->getJson("/interactions/gallery/image/{$image->id}/comments")->assertStatus($see ? 200 : 404);
        $as()->postJson("/interactions/gallery/image/{$image->id}/reaction")->assertStatus($viewer === null ? 401 : ($see ? 200 : 404));

        if ($viewer !== null) {
            $this->actingAs($viewer);
        }

        $block = (new GalleriesBlock)->resolve(['mode' => 'pick', 'galleryIds' => [$gallery->id], 'latest' => 3, 'eventId' => null]);
        expect(count($block['galleries']))->toBe($see ? 1 : 0, "block, {$who}, {$key}");

        $slider = (new GallerySliderBlock)->resolve(['galleryId' => $gallery->id]);
        expect($slider['found'])->toBe($see, "slider, {$who}, {$key}")
            ->and(count($slider['slides']))->toBe($see ? 1 : 0, "slider slides, {$who}, {$key}");

        app()->forgetScopedInstances();
        $this->withBrand($brand);
        $as()->get('/events/matrix-fest')->assertInertia(fn ($page) => $page->where('slotsAfter', fn ($slots) => collect($slots)
            ->where('component', 'gallery/EventGalleriesSection')
            ->flatMap(fn (array $slot) => $slot['props']['galleries'])
            ->contains(fn (array $tile): bool => $tile['slug'] === "matrix-{$key}") === $see));

        app()->forgetScopedInstances();
        $this->withBrand($brand);
    }
})->with('gallery viewers');
