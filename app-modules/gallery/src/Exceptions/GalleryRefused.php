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
    /** The form field the refusal belongs to, for `toValidationException()`. */
    public string $field = 'form';

    public static function eventRequired(): self
    {
        return self::on('eventId', __('Choose the event whose participants may see this gallery.'));
    }

    public static function unknownEvent(): self
    {
        return self::on('eventId', __('This event is not one of the brand\'s events.'));
    }

    public static function slugTaken(): self
    {
        return self::on('slug', __('Another gallery of this brand already uses this address.'));
    }

    public static function noReadyImage(): self
    {
        return self::on('publish', __('Publish needs at least one processed image.'));
    }

    public static function coverNotInGallery(): self
    {
        return self::on('coverImageId', __('The cover must be one of this gallery\'s images.'));
    }

    public static function notSameBrand(): self
    {
        return self::on('target', __('Galleries of different brands cannot share images.'));
    }

    public static function unknownImage(): self
    {
        return self::on('ids', __('One of the images is not in this gallery.'));
    }

    private static function on(string $field, string $message): self
    {
        $refusal = new self($message);
        $refusal->field = $field;

        return $refusal;
    }

    public function toValidationException(?string $field = null): ValidationException
    {
        return ValidationException::withMessages([$field ?? $this->field => $this->getMessage()]);
    }
}
