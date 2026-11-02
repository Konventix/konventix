<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

/**
 * One stage of the chain a notice type runs for an operator: a configured
 * row, or a stage of the type's default chain (D-ESC-08, D-NTF-06). The
 * chains page edits the first; the tick reads both through this shape.
 *
 * `brandIds` limits the stage to notices raised on those brands (D-NTF-03);
 * null means every brand. `requiresBrand` is a default stage's `brandOnly`:
 * a notice without a brand skips it.
 */
final readonly class ConfiguredChainStage
{
    /**
     * @param  list<string>|null  $brandIds
     */
    public function __construct(
        public int $position,
        public int $delayMinutes,
        public bool $pauseAtNight,
        public ChainStageTargets $targets,
        public ?array $brandIds = null,
        public bool $requiresBrand = false,
        public bool $isDefault = false,
    ) {}

    /**
     * Whether this stage exists for a notice raised on the given brand (null:
     * a notice without one). A stage that does not apply is passed over: its
     * delay is not waited for, and the next applicable stage follows the
     * previous one directly.
     */
    public function appliesTo(?string $brandId): bool
    {
        if ($this->requiresBrand && $brandId === null) {
            return false;
        }

        return $this->brandIds === null || ($brandId !== null && in_array($brandId, $this->brandIds, true));
    }
}
