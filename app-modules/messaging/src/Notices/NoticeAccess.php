<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Konventix\Messaging\Models\Notice;

/**
 * Who may acknowledge a notice (D-NTF-04): whoever can see its subject now,
 * as the subject's own module answers it (`NoticeSubject::viewers()`). The
 * same rule as the recipient guard (D-ESC-09), so whoever was told can
 * answer and nobody else can.
 */
final class NoticeAccess
{
    public function __construct(private readonly NoticeTypeRegistry $types) {}

    public function isViewer(Notice $notice, string $userId): bool
    {
        if ($this->types->subjectClassFor($notice->subject_type) === null) {
            return false;
        }

        return in_array($userId, $this->types->subjectFor($notice->subject_type)->viewers($notice->operator_id, $notice->brand_id), true);
    }
}
