<?php

declare(strict_types=1);

namespace Konventix\Platform\Interactions;

/**
 * Optional companion of {@see SubjectType}: a type whose removal needs the
 * brand the report was filed on (a profile's block notifies its owner on that
 * brand). The console resolves no ambient brand and `removeSubject()` carries
 * none, so {@see Subject::remove()} prefers this method when it exists.
 */
interface ModeratesSubjectInBrand
{
    public function removeSubjectInBrand(string $id, string $reason, ?string $moderatorUserId, string $brandId): void;
}
