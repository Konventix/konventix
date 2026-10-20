<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Interactions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Platform\Actions\Interactions\DeleteOwnComment;
use Konventix\Platform\Actions\Interactions\PostComment;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\Interactions\PostCommentInput;
use Konventix\Platform\Http\Controllers\Interactions\Concerns\ResolvesComment;
use Konventix\Platform\Interactions\InteractionRefused;
use Konventix\Platform\Interactions\InteractionsReader;

/**
 * `POST /interactions/comments/{comment}/replies` and
 * `DELETE /interactions/comments/{comment}` (ADR-0076): replies and
 * deletion address the comment itself, so the subject is resolved from it.
 */
final class CommentController
{
    use ResolvesComment;

    public function reply(Request $request, string $comment, InteractionsReader $reader, ActionDispatcher $dispatcher): JsonResponse
    {
        [$parent, $subject] = $this->resolveComment($request, $comment);
        $input = PostCommentInput::validateAndCreate($request->all());

        try {
            $reply = $dispatcher->dispatch(PostComment::class, $subject, $request->user(), $input->body, $parent);
        } catch (InteractionRefused $refusal) {
            throw $refusal->toValidationException('body');
        }

        return response()->json($reader->presentComment($reply, $subject, $request->user()), 201);
    }

    public function destroy(Request $request, string $comment, ActionDispatcher $dispatcher): Response
    {
        [$model, $subject] = $this->resolveComment($request, $comment);

        try {
            $dispatcher->dispatch(DeleteOwnComment::class, $model, $subject, $request->user());
        } catch (InteractionRefused) {
            abort(403);
        }

        return response()->noContent();
    }
}
