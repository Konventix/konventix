<?php

declare(strict_types=1);

namespace Konventix\Event\Support;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Event\Models\Event;

/**
 * Whether a name sent with Conclude, Cancel or Archive is the event's (D-EVL-02,
 * D-V1-18). The console's dialog (`resources/js/lib/transitionConfirm.ts`,
 * `nameMatches()`) compares the typed text trimmed and lowercased, so "what has
 * to match is the name as the operator sees it, not a precise string". This is
 * the same rule: surrounding whitespace and letter case do not count, inner
 * whitespace and every other character do, and an event with no name matches
 * nothing.
 */
final class ConfirmedEventName
{
    public static function matches(string $typed, string $name): bool
    {
        $wanted = mb_strtolower(Str::trim($name));

        return $wanted !== '' && mb_strtolower(Str::trim($typed)) === $wanted;
    }

    /** A 422 on `name` when it is not the event's: nothing has been changed yet. */
    public static function require(string $typed, Event $event): void
    {
        if (! self::matches($typed, $event->name)) {
            throw ValidationException::withMessages([
                'name' => __('The name does not match this event. Send the event\'s exact name to confirm.'),
            ]);
        }
    }
}
