<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions\Concerns;

use Illuminate\Database\UniqueConstraintViolationException;
use Konventix\Gallery\Data\GalleryInput;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Exceptions\GalleryRefused;
use Konventix\Gallery\Models\EventSummary;
use Konventix\Gallery\Models\Gallery;

/**
 * The database-dependent rules of a gallery's master data, shared by create
 * and update (ADR-0029: the brand comes from the argument, never from a host
 * context the console does not have).
 */
trait WritesGalleryInput
{
    private function write(string $brandId, ?Gallery $gallery, GalleryInput $input): Gallery
    {
        if ($input->visibility === GalleryVisibility::Event && $input->eventId === null) {
            throw GalleryRefused::eventRequired();
        }

        if ($input->eventId !== null && ! EventSummary::withoutBrandScope()->where('brand_id', $brandId)->where('event_id', $input->eventId)->exists()) {
            throw GalleryRefused::unknownEvent();
        }

        $taken = Gallery::withoutBrandScope()->where('brand_id', $brandId)->where('slug', $input->slug)
            ->when($gallery !== null, fn ($query) => $query->whereKeyNot($gallery?->id))->exists();

        if ($taken) {
            throw GalleryRefused::slugTaken();
        }

        if ($input->coverImageId !== null && ($gallery === null || ! $gallery->readyImages()->withoutGlobalScopes()->whereKey($input->coverImageId)->exists())) {
            throw GalleryRefused::coverNotInGallery();
        }

        $gallery ??= new Gallery;
        $gallery->fill([
            'event_id' => $input->eventId,
            'name' => $input->name,
            'slug' => $input->slug,
            'description' => $input->description,
            'cover_image_id' => $input->coverImageId,
            'visibility' => $input->visibility,
            'comment_mode' => $input->commentMode,
        ]);

        try {
            $gallery->forceFill(['brand_id' => $brandId])->save();
        } catch (UniqueConstraintViolationException) {
            // Lost a race for the slug between the check and the insert.
            throw GalleryRefused::slugTaken();
        }

        return $gallery;
    }
}
