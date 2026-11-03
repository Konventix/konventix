<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

/**
 * What `RaiseNotice` did: the notice's id (null when the operator switched
 * the type off), the mode it was raised in, and whether an earlier raise
 * with the same dedupe key already existed (then nothing was sent again).
 */
final readonly class RaisedNotice
{
    public function __construct(
        public ?string $noticeId,
        public NoticeDelivery $delivery,
        public bool $duplicate = false,
    ) {}
}
