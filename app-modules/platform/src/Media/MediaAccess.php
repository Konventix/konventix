<?php

declare(strict_types=1);

namespace Konventix\Platform\Media;

/**
 * ADR-0077: who may fetch a media item's bytes. `library` is every item
 * that exists today (the picker's), `public` a public gallery's image
 * (served by /media, hidden from the picker), `protected` a restricted
 * gallery's image — never served by /media and never handed out as a
 * direct object URL; the gallery route checks visibility per request.
 */
enum MediaAccess: string
{
    case Library = 'library';
    case Public = 'public';
    case Protected = 'protected';
}
