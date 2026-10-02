<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Gallery\Enums\GalleryState;
use Konventix\Gallery\Models\Gallery;

/**
 * Back to draft; `published_at` is kept so a republish keeps its date.
 */
final class UnpublishGallery
{
    public function __construct(private readonly SyncGalleryMediaAccess $sync) {}

    public function handle(Gallery $gallery): Gallery
    {
        return DB::transaction(function () use ($gallery): Gallery {
            $was = $gallery->isServedPublicly();
            $gallery->forceFill(['state' => GalleryState::Draft])->save();
            $this->sync->handle($gallery, $was);

            return $gallery->refresh();
        });
    }
}
