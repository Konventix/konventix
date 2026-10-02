<?php

declare(strict_types=1);

namespace Konventix\Content\Enums;

/**
 * Content's capability catalogue (ADR-0013).
 *
 * Authoring and publishing are separate capabilities. Comment moderation is
 * Platform's (`platform.moderate-interactions`, ADR-0076).
 */
enum Permission: string
{
    case ViewEntries = 'content.view-entries';
    case ManageEntries = 'content.manage-entries';
    case PublishEntries = 'content.publish-entries';
}
