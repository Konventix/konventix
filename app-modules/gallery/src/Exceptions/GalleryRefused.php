<?php

declare(strict_types=1);

namespace Konventix\Gallery\Exceptions;

use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * An organiser-facing refusal from a gallery action, in the console
 * language (ADR-0068). Controllers turn it into a 422 on the named field.
 */
final class GalleryRefused extends RuntimeException
{
    public static function eventRequired(): self
    {
        return new self(__('Choose the event whose participants may see this gallery.'));
    }

    public static function unknownEvent(): self
    {
        return new self(__('This event is not one of the brand\'s events.'));
    }

    public static function slugTaken(): self
    {
        return new self(__('Another gallery of this brand already uses this address.'));
    }

    public static function noReadyImage(): self
    {
        return new self(__('Publish needs at least one processed image.'));
    }

    public static function coverNotInGallery(): self
    {
        return new self(__('The cover must be one of this gallery\'s images.'));
    }

    public static function notSameBrand(): self
    {
        return new self(__('Galleries of different brands cannot share images.'));
    }

    public static function unknownImage(): self
    {
        return new self(__('One of the images is not in this gallery.'));
    }

    public function toValidationException(string $field): ValidationException
    {
        return ValidationException::withMessages([$field => $this->getMessage()]);
    }
}
