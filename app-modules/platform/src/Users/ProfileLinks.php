<?php

declare(strict_types=1);

namespace Konventix\Platform\Users;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Which profile pages a viewer may open, asked in one batch by the modules
 * that print a `/u/{username}` link (news authors, comment authors, the
 * attendee list). A profile's visibility is Community's rule (ADR-0052) and
 * `/u/{username}` answers 404 for every denial on purpose (ADR-0051 §7), so a
 * link the viewer cannot follow must not be printed at all.
 *
 * Community binds this; where it is not installed nothing is bound and
 * callers print no link. Bound as a plain class: an implementation must
 * capture no scoped binding (`.ai/rules/providers.md`).
 */
interface ProfileLinks
{
    /**
     * The given account ULIDs whose profile page the viewer may open on the
     * current brand — a guest when `$viewer` is null. One round of queries
     * for the whole list, whatever its length.
     *
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public function openable(array $userIds, ?Authenticatable $viewer): array;
}
