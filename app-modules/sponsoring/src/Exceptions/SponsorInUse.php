<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Exceptions;

use Illuminate\Validation\ValidationException;

/**
 * D-SPO-05: a sponsor cannot be deleted while an event's or a competition's
 * selection, a prize or a page block still shows it. It stays a
 * `ValidationException` (the `sponsor` field) so the console answers it as a
 * form error exactly as before; the token API catches it by type and answers
 * 409 `in_use`, the way every other "still referenced" delete does.
 */
final class SponsorInUse extends ValidationException
{
    public static function make(): self
    {
        return self::withMessages([
            'sponsor' => __('This sponsor is still chosen for an event or a competition, named by a prize or shown in a page block. Deactivate it instead.'),
        ]);
    }
}
