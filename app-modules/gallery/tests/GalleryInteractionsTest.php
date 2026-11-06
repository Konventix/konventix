<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\Interactions\ReportSubject;
use Konventix\Platform\Actions\Interactions\ResolveReport;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Enums\ReportResolution;
use Konventix\Platform\Enums\ReportState;
use Konventix\Platform\Interactions\Subjects;
use Konventix\Platform\Interactions\SubjectTypeRegistry;
use Konventix\Platform\Models\Brand;

beforeEach(function (): void {
    Storage::fake('media');
    $this->brand = $this->withBrand();
    $this->activateModule('gallery', $this->brand);
});

it('comments, likes and reports on an image the viewer may see, in the gallery\'s comment mode', function (): void {
    $gallery = Gallery::factory()->published()->visibility(GalleryVisibility::Members)->create(['comment_mode' => CommentMode::Premoderated]);
    $image = galleryReadyImage($gallery);
    $viewer = User::factory()->create();
    $base = "/interactions/gallery/image/{$image->id}";

    $this->getJson("{$base}/comments")->assertNotFound();
    $this->actingAs($viewer)->getJson("{$base}/comments")->assertOk()->assertJsonPath('mode', 'premoderated');
    $this->actingAs($viewer)->postJson("{$base}/comments", ['body' => 'Nice'])->assertCreated()->assertJsonPath('state', 'pending');
    $this->actingAs($viewer)->postJson("{$base}/reaction")->assertOk()->assertJsonPath('count', 1);
    $this->actingAs($viewer)->postJson("{$base}/reports", ['reason' => 'personal_rights'])->assertNoContent();
});

it('turns comments off where the gallery says so but keeps likes', function (): void {
    $image = galleryReadyImage(Gallery::factory()->published()->create(['comment_mode' => CommentMode::Off]));
    $viewer = User::factory()->create();

    $this->actingAs($viewer)->postJson("/interactions/gallery/image/{$image->id}/comments", ['body' => 'x'])->assertUnprocessable();
    $this->actingAs($viewer)->postJson("/interactions/gallery/image/{$image->id}/reaction")->assertOk();
});

it('answers 404 for another brand\'s image on this host', function (): void {
    $this->withBrand(Brand::factory()->create(['operator_id' => $this->brand->operator_id, 'slug' => 'gal-int-other']));
    $foreign = galleryReadyImage(Gallery::factory()->published()->create());
    $this->withBrand($this->brand);
    $viewer = User::factory()->create();

    $this->actingAs($viewer)->getJson("/interactions/gallery/image/{$foreign->id}/comments")->assertNotFound();
    $this->actingAs($viewer)->postJson("/interactions/gallery/image/{$foreign->id}/reaction")->assertNotFound();
});

it('removes the image when a moderator removes the subject', function (): void {
    $gallery = Gallery::factory()->published()->create();
    $image = galleryReadyImage($gallery);

    app(SubjectTypeRegistry::class)->find('gallery', 'image')->removeSubject($image->id, 'Personal rights', 'moderator-ulid');

    expect(GalleryImage::withoutBrandScope()->find($image->id))->toBeNull();
});

it('removes the image when no moderator is named, as a token decision does (#741)', function (): void {
    $image = galleryReadyImage(Gallery::factory()->published()->create());
    app(ReportSubject::class)->handle(app(Subjects::class)->resolve('gallery', 'image', $image->id, null), User::factory()->create(), ReportReason::PersonalRights, null);

    $closed = app(ResolveReport::class)->handle((string) $this->brand->getKey(), 'gallery', 'image', $image->id, ReportState::Upheld, ReportResolution::SubjectRemoved, null, 'Personal rights');

    expect($closed['closed'])->toBe(1)->and(GalleryImage::withoutBrandScope()->find($image->id))->toBeNull();
});

it('upholds a report with the subject removed end to end, leaving no image, report or counter row', function (): void {
    $image = galleryReadyImage(Gallery::factory()->published()->create());
    $subject = app(Subjects::class)->resolve('gallery', 'image', $image->id, null);
    app(ReportSubject::class)->handle($subject, User::factory()->create(), ReportReason::PersonalRights, null);

    $closed = app(ResolveReport::class)->handle((string) $this->brand->getKey(), 'gallery', 'image', $image->id, ReportState::Upheld, ReportResolution::SubjectRemoved, (string) Str::ulid(), 'Personal rights');

    expect($closed['closed'])->toBe(1)
        ->and(GalleryImage::withoutBrandScope()->find($image->id))->toBeNull()
        ->and(DB::table('interaction_subject_counters')->where('subject_id', $image->id)->count())->toBe(0)
        ->and(DB::table('interaction_reports')->where('subject_id', $image->id)->count())->toBe(0);
});

it('describes an image for the queue with a console thumbnail and the event', function (): void {
    $gallery = Gallery::factory()->published()->forEvent('01K00000000000000000000000')->create(['name' => 'Summer LAN', 'slug' => 'summer-lan']);
    $image = galleryReadyImage($gallery, ['caption' => null]);

    $description = app(SubjectTypeRegistry::class)->find('gallery', 'image')->describe($image->id);

    expect($description->label)->toBe(__('Image in :gallery', ['gallery' => 'Summer LAN']))
        ->and($description->url)->toBe("/gallery/summer-lan/{$image->id}")
        ->and($description->thumbnailUrl)->toContain("/admin/galleries/images/{$image->id}/thumb")
        ->and($description->eventId)->toBe('01K00000000000000000000000')
        ->and($description->removable)->toBeTrue();
});

it('keeps the moderator, outcome, report reasons and reason text in the audit after a removal by moderation', function (): void {
    $image = galleryReadyImage(Gallery::factory()->published()->create());
    $subject = app(Subjects::class)->resolve('gallery', 'image', $image->id, null);
    app(ReportSubject::class)->handle($subject, User::factory()->create(), ReportReason::PersonalRights, null);
    $moderator = User::factory()->create();

    app(ResolveReport::class)->handle((string) $this->brand->getKey(), 'gallery', 'image', $image->id, ReportState::Upheld, ReportResolution::SubjectRemoved, (string) $moderator->getKey(), 'Shows a minor without consent');

    $audit = DB::table('audit_log_entries')->where('action', 'platform.interactions.report-resolved')->where('subject_id', $image->id)->sole();

    expect($audit->actor_user_id)->toBe($moderator->getKey())
        ->and(json_decode($audit->context, true))->toMatchArray([
            'module' => 'gallery',
            'subject_type' => 'image',
            'state' => 'upheld',
            'resolution' => 'subject_removed',
            'report_count' => 1,
            'report_reasons' => 'personal_rights',
            'reason' => 'Shows a minor without consent',
        ])
        ->and(DB::table('interaction_reports')->where('subject_id', $image->id)->count())->toBe(0);
});
