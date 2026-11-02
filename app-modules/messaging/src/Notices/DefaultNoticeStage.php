<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use InvalidArgumentException;

/**
 * One stage of a notice type's default chain: what applies while an operator
 * has configured no chain for the type (D-ESC-08, D-NTF-06). Declared by the
 * module next to its `NoticeType`, resolved when the stage fires.
 *
 * Targets, in any mix:
 * - `operatorAdmins`: the holders of `platform.access-admin` on the
 *   operator's team (stage 1 of D-ESC-08 and of D-NTF-06);
 * - `permissions`: the holders of these capabilities on the notice's brand
 *   team (`support.triage-requests`, `commerce.manage-products`); a notice
 *   without a brand resolves nobody through them;
 * - `roleKeys`: holders of these roles (`default:<key>` or `name:<name>`,
 *   Platform's `RoleHolders`) on the notice's brand, or on every brand of the
 *   operator for a notice without one;
 * - `onCall`: whoever is on call when the stage fires (D-NTF-10).
 *
 * `brandOnly` drops the stage for a notice raised without a brand: D-ESC-08
 * has "stage 1 only" for a console filing, which is a stage that does not
 * exist rather than one that reaches nobody.
 *
 * Delays follow D-ESC-03: 0..10 080 minutes; the night pause is D-ESC-04's.
 */
final readonly class DefaultNoticeStage
{
    /**
     * @param  list<string>  $permissions
     * @param  list<string>  $roleKeys
     */
    public function __construct(
        public int $delayMinutes = 0,
        public bool $pauseAtNight = false,
        public bool $operatorAdmins = false,
        public array $permissions = [],
        public array $roleKeys = [],
        public bool $onCall = false,
        public bool $brandOnly = false,
    ) {
        if ($delayMinutes < 0 || $delayMinutes > ChainLimits::MAX_DELAY) {
            throw new InvalidArgumentException(sprintf('A default stage delay must be between 0 and %d minutes.', ChainLimits::MAX_DELAY));
        }

        if (! $operatorAdmins && ! $onCall && $permissions === [] && $roleKeys === []) {
            throw new InvalidArgumentException('A default stage needs at least one target.');
        }
    }
}
