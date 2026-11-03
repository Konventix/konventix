<?php

declare(strict_types=1);

namespace Konventix\Messaging\Enums;

use Konventix\Platform\Permissions\DeclaresOperatorOnlyCapabilities;

/**
 * Messaging's capability catalogue (ADR-0013). Code, not data: role -> grant
 * mapping is per-brand data managed through spatie/laravel-permission.
 *
 * Seeing that a message was sent and reading its rendered body are separate
 * capabilities on purpose — the body usually carries personal data.
 *
 * Managing the notice chains is operator-only (#649 AP3, D-NTF-03): who is
 * paged, in which order and after how long is decided for the whole
 * instance, so no brand role may hold it.
 */
enum Permission: string implements DeclaresOperatorOnlyCapabilities
{
    case ViewMessageLog = 'messaging.view-message-log';
    case ViewMessageContent = 'messaging.view-message-content';
    case ResendMessage = 'messaging.resend-message';
    case ManageMessageTemplates = 'messaging.manage-message-templates';
    case ManageSenderIdentity = 'messaging.manage-sender-identity';
    case ManageSuppressionList = 'messaging.manage-suppression-list';
    case ManageNoticeChains = 'messaging.manage-notice-chains';

    public static function operatorOnly(): array
    {
        return [self::ManageNoticeChains];
    }
}
