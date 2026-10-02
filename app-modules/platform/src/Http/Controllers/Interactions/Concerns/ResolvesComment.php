<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Interactions\Concerns;

use Illuminate\Http\Request;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Interactions\Subject;
use Konventix\Platform\Interactions\Subjects;
use Konventix\Platform\Models\InteractionComment;

/**
 * A comment the viewer may see, with its resolved subject — or a 404. The
 * query runs under the ambient `BrandScope`, so another brand's comment id
 * is simply not found (Review Focus 1).
 */
trait ResolvesComment
{
    /**
     * @return array{InteractionComment, Subject}
     */
    private function resolveComment(Request $request, string $comment): array
    {
        $model = InteractionComment::query()->find($comment);
        abort_if($model === null, 404);

        $subject = app(Subjects::class)->resolve($model->module, $model->subject_type, $model->subject_id, $request->user());
        $viewerId = $request->user()?->getAuthIdentifier();
        $shown = $model->state === CommentState::Visible
            || ($model->state === CommentState::Pending && $viewerId !== null && $model->author_user_id === (string) $viewerId);

        abort_unless($shown, 404);

        return [$model, $subject];
    }
}
