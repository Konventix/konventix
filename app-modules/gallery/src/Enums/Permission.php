<?php

declare(strict_types=1);

namespace Konventix\Gallery\Enums;

/**
 * Gallery's capability catalogue (ADR-0013): one capability, managing a
 * brand's galleries — creating, uploading, ordering, publishing, moving
 * between visibilities.
 */
enum Permission: string
{
    case ManageGalleries = 'gallery.manage-galleries';
}
