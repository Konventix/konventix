<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Interactions\Concerns;

use Illuminate\Http\Request;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Interactions\Subject;
use Konventix\Platform\Interactions\Subjects;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Queries\VisibleCommentQuery;

/**
 * A comment the viewer may see, with its resolved subject — or a 404. The
 * Query runs under the ambient `BrandScope`, so another brand's comment id
 * is simply not found (Review Focus 1).
 */
trait ResolvesComment
{
    /**
     * The comment and its subject (step-5 Task 11 ruling 4): the comment
     * through `VisibleCommentQuery` (404 for a hidden, removed or foreign
     * one), the subject through its registry's read rule.
     *
     * @return array{0: InteractionComment, 1: Subject}
     */
    private function resolveComment(Request $request, string $comment): array
    {
        $model = app(ActionDispatcher::class)->query(VisibleCommentQuery::class)->whereKey($comment)->firstOrFail();
        $subject = app(Subjects::class)->resolve($model->module, $model->subject_type, $model->subject_id, $request->user());

        return [$model, $subject];
    }
}
