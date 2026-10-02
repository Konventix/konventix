<?php

declare(strict_types=1);

namespace Konventix\Platform\Interactions;

use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * A participant-facing refusal from an interaction action, in the reader's
 * language (ADR-0068). Controllers turn it into a 422 on the named field.
 */
final class InteractionRefused extends RuntimeException
{
    public static function bodyLength(int $max): self
    {
        return new self(__('A comment needs between 1 and :max characters.', ['max' => $max]));
    }

    public static function commentsClosed(): self
    {
        return new self(__('Comments are closed here.'));
    }

    public static function notAllowed(): self
    {
        return new self(__('You cannot do that here.'));
    }

    public static function ownComment(): self
    {
        return new self(__('You cannot react to your own comment.'));
    }

    public static function alreadyReported(): self
    {
        return new self(__('You have already reported this.'));
    }

    public static function noteTooLong(int $max): self
    {
        return new self(__('The note may have at most :max characters.', ['max' => $max]));
    }

    public static function notAvailable(): self
    {
        return new self(__('This comment is no longer available.'));
    }

    public function toValidationException(string $field = 'body'): ValidationException
    {
        return ValidationException::withMessages([$field => $this->getMessage()]);
    }
}
