<?php

declare(strict_types=1);

namespace Konventix\Platform\Enums;

/** What a subject type may allow on the subject itself (see `LimitsInteractions`). */
enum InteractionKind: string
{
    case Comment = 'comment';
    case React = 'react';
    case Report = 'report';
}
