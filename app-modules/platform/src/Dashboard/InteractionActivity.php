<?php

declare(strict_types=1);

namespace Konventix\Platform\Dashboard;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Concerns\NarrowsToConsoleScope;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Models\InteractionReaction;

/**
 * A module's interaction rows for a dashboard card (step-5 §6, R72): the
 * comments and reactions of one brand on one module's subjects.
 *
 * The tables are Platform's, so a module's card asks here instead of
 * importing the models (ADR-0004); the builders are returned because the
 * card combines them in SQL. The brand is narrowed to the reader's console
 * scope here, fail-closed (#560): a system actor reads what it asks for, a
 * person whose scope is not resolved, or who may not reach the brand, reads
 * nothing. The capability is the card's own Query's, which the card's
 * controller dispatches before it asks here — a Query has one capability,
 * and each module's card has its own.
 */
final class InteractionActivity
{
    use NarrowsToConsoleScope;

    /**
     * The visible comments (a held or removed one is not a post) on
     * `$module`'s subjects in `$brandId`.
     *
     * @return Builder<covariant Model>
     */
    public function visibleComments(Actor $actor, string $brandId, string $module): Builder
    {
        return InteractionComment::withoutBrandScope()
            ->whereIn('brand_id', $this->withinScope($actor, [$brandId]))
            ->where('module', $module)
            ->where('state', CommentState::Visible);
    }

    /**
     * The reactions on `$module`'s subjects in `$brandId`.
     *
     * @return Builder<covariant Model>
     */
    public function reactions(Actor $actor, string $brandId, string $module): Builder
    {
        return InteractionReaction::withoutBrandScope()
            ->whereIn('brand_id', $this->withinScope($actor, [$brandId]))
            ->where('module', $module);
    }
}
