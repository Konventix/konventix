<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Konventix\Messaging\Models\Notice;

/**
 * Who may acknowledge a notice (D-NTF-04): whoever can see its subject now,
 * as the subject's own module answers it (`NoticeSubject::viewers()`). The
 * same rule as the recipient guard (D-ESC-09), so whoever was told can
 * answer and nobody else can.
 *
 * Nobody may acknowledge a notice of a type that opted out
 * (`NoticeType::$acknowledgeable` false, Support's request notices): its
 * subject's own reactions are what stop the chain, and an acknowledgement
 * would stop it without anybody having looked at the request (D-NTF-04,
 * "Support behaelt seine Reaktionen").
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

    /**
     * Whether the notice's type offers an acknowledgement at all. A type
     * nobody registers any more offers none: there is no chain left to stop.
     */
    public function isAcknowledgeable(Notice $notice): bool
    {
        return $this->types->has($notice->notice_type) && $this->types->get($notice->notice_type)->acknowledgeable;
    }

    public function canAcknowledge(Notice $notice, string $userId): bool
    {
        return $this->isAcknowledgeable($notice) && $this->isViewer($notice, $userId);
    }
}
