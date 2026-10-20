<?php

declare(strict_types=1);

namespace Konventix\Platform\Dashboard;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Models\InteractionReaction;

/**
 * A module's interaction rows for a dashboard card (step-5 §6, R72): the
 * comments and reactions of one brand on one module's subjects. The tables
 * are Platform's, so a module's card asks here instead of importing the
 * models (ADR-0004); the caller has already authorized its own Query.
 */
final class InteractionActivity
{
    /**
     * The visible comments (a held or removed one is not a post) on
     * `$module`'s subjects in `$brandId`.
     *
     * @return Builder<covariant Model>
     */
    public static function visibleComments(string $brandId, string $module): Builder
    {
        return InteractionComment::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('module', $module)
            ->where('state', CommentState::Visible);
    }

    /**
     * The reactions on `$module`'s subjects in `$brandId`.
     *
     * @return Builder<covariant Model>
     */
    public static function reactions(string $brandId, string $module): Builder
    {
        return InteractionReaction::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('module', $module);
    }
}
