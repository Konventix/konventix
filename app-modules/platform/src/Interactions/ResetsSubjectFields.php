<?php

declare(strict_types=1);

namespace Konventix\Platform\Interactions;

/**
 * Optional companion of {@see SubjectType}: a subject whose owner's content
 * a moderator may reset field by field instead of removing the subject (a
 * profile's tagline, avatar …). The choices a moderator sees are
 * `SubjectDescription::$resettable`; the module does the reset and tells its
 * owner. Brand-named for the same reason as {@see ModeratesSubjectInBrand}.
 */
interface ResetsSubjectFields
{
    /**
     * @param  list<string>  $fields  keys of `describe()->resettable`
     * @return list<string> labels of the fields that were left alone (the moderator is told); empty when all were reset
     */
    public function resetSubjectFields(string $id, array $fields, string $reason, ?string $moderatorUserId, string $brandId): array;
}
