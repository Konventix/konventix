<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Konventix\Admission\Actions\CollapseCrewAdmissions;
use Konventix\Admission\Models\Admission;

/**
 * What {@see CollapseCrewAdmissions} did for one
 * person and event: the ticket that stays, the duplicates it revoked, whether
 * it cleared a validity window, and how many printed labels it carried over.
 */
final readonly class CollapsedCrewTickets
{
    /**
     * @param  list<string>  $revokedIds
     * @param  list<string>  $lockedRevokedIds  revoked duplicates that held a ticket lock, whose
     *                                          tournament entry the revocation releases (ADR-0085)
     */
    public function __construct(
        public Admission $survivor,
        public array $revokedIds,
        public bool $windowCleared,
        public int $labelsCarriedOver,
        public array $lockedRevokedIds = [],
    ) {}

    public function changed(): bool
    {
        return $this->revokedIds !== [] || $this->windowCleared || $this->labelsCarriedOver > 0;
    }
}
