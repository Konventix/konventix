<?php

declare(strict_types=1);

namespace Konventix\Platform\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * Somebody reset a brand's stored theme choices (D-THM-06): every member of
 * the brand sees the default theme until they choose again. Audit-logged
 * through Compliance's wildcard subscriber; no module consumes it.
 */
final readonly class BrandThemeChoicesReset implements AuditableEvent
{
    public function __construct(
        public string $brandId,
        public ?string $actorUserId,
        public int $removedChoices,
        public int $generation,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'platform.theme-choices.reset',
            subjectId: $this->brandId,
            brandId: $this->brandId,
            actorUserId: $this->actorUserId,
            context: [
                'removed_choices' => $this->removedChoices,
                'generation' => $this->generation,
            ],
        );
    }
}
