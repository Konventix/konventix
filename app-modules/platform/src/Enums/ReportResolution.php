<?php

declare(strict_types=1);

namespace Konventix\Platform\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
enum ReportResolution: string
{
    case Hidden = 'hidden';
    case Removed = 'removed';
    case SubjectRemoved = 'subject_removed';
    case FieldsReset = 'fields_reset';
    case None = 'none';
}
