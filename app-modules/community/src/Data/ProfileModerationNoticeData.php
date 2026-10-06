<?php

declare(strict_types=1);

namespace Konventix\Community\Data;

use Spatie\LaravelData\Data;

/**
 * The typed payload behind `community.profile-blocked` and
 * `community.profile-fields-reset` (Messaging templates). Branch-free for the
 * template editor (`TemplateOverrideGuard` allows plain echoes only): every
 * sentence that varies is composed here, once per locale, the way Support's
 * notices do. `url` is the settings page — the in-app channel makes it the
 * notification's action link.
 */
final class ProfileModerationNoticeData extends Data
{
    public function __construct(
        public readonly string $brandName,
        public readonly string $brandUrl,
        public readonly string $url,
        public readonly string $reasonLineDe,
        public readonly string $reasonLineEn,
        public readonly string $fieldsDe,
        public readonly string $fieldsEn,
    ) {}
}
