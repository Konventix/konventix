<?php

declare(strict_types=1);

namespace Konventix\Community\Enums;

/**
 * Why a shoutbox write was refused, in a form a surface can branch on
 * (spec §6, D-COM-08, D-COM-09).
 *
 * **`ShoutboxWriteException`'s sentence is translated prose for a participant
 * to read; this is the machine-readable half, and no surface should ever
 * parse the former to work out the latter.** The sentence lives in
 * exactly one place — the exception — which only works if the code that
 * renders it has another way to ask what happened.
 *
 * `field()` is that mapping made explicit: the room page turns a refusal
 * into a `ValidationException` on the form field the refusal belongs to,
 * and every case here names one. `body` is `PostMessageData`'s only field,
 * the one the client already submitted rather than a label invented here.
 *
 * The backed values are snake_case because they cross the wire; the cases
 * are TitleCase because they are PHP.
 */
enum ShoutboxRefusal: string
{
    case RoomLocked = 'room_locked';
    case RoomClosed = 'room_closed';
    case Muted = 'muted';
    case MessageEmpty = 'message_empty';
    case MessageTooLong = 'message_too_long';
    case TooManyMessages = 'too_many_messages';

    /**
     * The room's subject no longer takes lines — a finished match, a
     * finished competition (spec A3.2, A6). Not a lock: nobody can lift it
     * from the room.
     */
    case ReadOnly = 'read_only';

    /**
     * The submitted field this refusal belongs on, so that a controller can
     * write `ValidationException::withMessages([$cause->field() => [...]])`
     * without a match of its own.
     */
    public function field(): string
    {
        return 'body';
    }
}
