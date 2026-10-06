<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Illuminate\Http\UploadedFile;
use Konventix\Event\Models\Event;
use Konventix\Gallery\Actions\CreateGallery;
use Konventix\Gallery\Actions\PublishGallery;
use Konventix\Gallery\Actions\UploadGalleryImage;
use Konventix\Gallery\Data\GalleryInput;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Jobs\ProcessGalleryImage;
use Konventix\Gallery\Models\Gallery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Models\Brand;

/**
 * A brand's gallery (ADR-0077): "Impressions" of its first event, three
 * placeholder photos pushed through the real upload action and published,
 * so the public gallery pages and the galleries console have a row to show.
 *
 * Each image is processed in this process (`dispatchSync`) rather than left
 * to the queue: publishing refuses a gallery without a ready image, and the
 * queued copy the upload dispatches finds the image ready and does nothing.
 *
 * Only for an archetype that runs Gallery (the LAN); idempotent per brand.
 */
final class DemoGallerySeeder
{
    private const string SLUG = 'impressions';

    public function __construct(
        private readonly ActionDispatcher $dispatcher,
    ) {}

    public function handle(Brand $brand, ?Event $event): void
    {
        if (Gallery::withoutBrandScope()->where('brand_id', $brand->getKey())->where('slug', self::SLUG)->exists()) {
            return;
        }

        $system = $this->dispatcher->as(Actor::system('gallery:demo-seed'));

        $gallery = $system->dispatch(CreateGallery::class, (string) $brand->getKey(), new GalleryInput(
            name: "{$brand->name} Impressions",
            slug: self::SLUG,
            description: 'Snapshots from the hall.',
            eventId: $event?->getKey() === null ? null : (string) $event->getKey(),
            visibility: GalleryVisibility::Public,
            commentMode: CommentMode::Open,
        ));

        foreach ([[37, 99, 235], [16, 185, 129], [234, 88, 12]] as $index => $colour) {
            $image = $system->dispatch(UploadGalleryImage::class, $gallery, $this->photo('impression-'.($index + 1).'.jpg', $colour), null);
            ProcessGalleryImage::dispatchSync($image->id);
        }

        $system->dispatch(PublishGallery::class, $gallery->refresh());
    }

    /**
     * A flat landscape JPEG in one colour — enough for the grid and the
     * expanded panel to have something to lay out.
     *
     * @param  array{int<0, 255>, int<0, 255>, int<0, 255>}  $colour
     */
    private function photo(string $filename, array $colour): UploadedFile
    {
        $image = imagecreatetruecolor(1200, 800);
        $fill = imagecolorallocate($image, ...$colour);
        imagefilledrectangle($image, 0, 0, 1200, 800, $fill === false ? 0 : $fill);

        $path = (string) tempnam(sys_get_temp_dir(), 'konventix-gallery-');
        imagejpeg($image, $path, 82);

        // `test: true` skips the is_uploaded_file() check — the file comes
        // from this process, not from a POST.
        return new UploadedFile($path, $filename, 'image/jpeg', test: true);
    }
}
