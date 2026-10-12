<?php

declare(strict_types=1);

namespace Konventix\Platform\Blocks;

/**
 * Marks a block type whose public component lets a guest submit something —
 * a sign-up, a contact or newsletter form (spec 0.24.0 §4b).
 *
 * A static page holding such a block opts out of the guest page cache
 * (`GuestPageCache::doNotCache()`), so it is never stored: a stored page
 * reaches the next guest without a session, and a form rendered for one
 * session belongs to it. No
 * block type implements it yet (every public block today only links or
 * shows); a module adding a form block implements it beside `BlockType`.
 */
interface RendersGuestForm {}
