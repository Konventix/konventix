<?php

declare(strict_types=1);

namespace Konventix\Faq\Enums;

/**
 * FAQ's capability catalogue (ADR-0013): one capability, maintaining a
 * brand's help page — creating, editing, ordering, publishing and deleting
 * categories and questions (D-FAQ-09).
 */
enum Permission: string
{
    case ManageEntries = 'faq.manage-entries';
}
