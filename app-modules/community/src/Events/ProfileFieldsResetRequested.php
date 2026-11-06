<?php

declare(strict_types=1);

namespace Konventix\Community\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A moderator reset parts of a profile (#110). Contract event: Identity owns
 * the columns and the images, so Identity resets them and announces the new
 * profile with its own events. `fields` ⊆ tagline, status_emoji,
 * social_links, avatar, banner. Audited with the field NAMES — never values.
 */
final readonly class ProfileFieldsResetRequested implements AuditableEvent
{
    /**
     * @param  list<string>  $fields
     */
    public function __construct(
        public string $userId,
        public string $brandId,
        public array $fields,
        public ?string $moderatorUserId,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'community.profile.fields-reset',
            subjectId: $this->userId,
            brandId: $this->brandId,
            actorUserId: $this->moderatorUserId,
            context: ['fields' => implode(',', $this->fields)],
        );
    }
}
