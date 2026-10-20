<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Interactions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Actions\Interactions\ReactToComment;
use Konventix\Platform\Actions\Interactions\ReactToSubject;
use Konventix\Platform\Actions\Interactions\UnreactToComment;
use Konventix\Platform\Actions\Interactions\UnreactToSubject;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\Interactions\ReactionStateData;
use Konventix\Platform\Http\Controllers\Interactions\Concerns\ResolvesComment;
use Konventix\Platform\Interactions\InteractionRefused;
use Konventix\Platform\Interactions\Subjects;

/**
 * Likes on a subject or on a comment (ADR-0076). Both directions are
 * idempotent and answer the new count; a refusal is a 422 on `reaction`
 * (subject) or `comment` (comment).
 */
final class ReactionController
{
    use ResolvesComment;

    public function storeSubject(Request $request, string $module, string $type, string $id, Subjects $subjects, ActionDispatcher $dispatcher): JsonResponse
    {
        $subject = $subjects->resolve($module, $type, $id, $request->user());

        return $this->answer(fn (): int => $dispatcher->dispatch(ReactToSubject::class, $subject, $request->user()), true, 'reaction');
    }

    public function destroySubject(Request $request, string $module, string $type, string $id, Subjects $subjects, ActionDispatcher $dispatcher): JsonResponse
    {
        $subject = $subjects->resolve($module, $type, $id, $request->user());

        return $this->answer(fn (): int => $dispatcher->dispatch(UnreactToSubject::class, $subject, $request->user()), false, 'reaction');
    }

    public function storeComment(Request $request, string $comment, ActionDispatcher $dispatcher): JsonResponse
    {
        [$model, $subject] = $this->resolveComment($request, $comment);

        return $this->answer(fn (): int => $dispatcher->dispatch(ReactToComment::class, $model, $subject, $request->user()), true, 'comment');
    }

    public function destroyComment(Request $request, string $comment, ActionDispatcher $dispatcher): JsonResponse
    {
        [$model, $subject] = $this->resolveComment($request, $comment);

        return $this->answer(fn (): int => $dispatcher->dispatch(UnreactToComment::class, $model, $subject, $request->user()), false, 'comment');
    }

    /**
     * @param  callable(): int  $act
     */
    private function answer(callable $act, bool $reacted, string $field): JsonResponse
    {
        try {
            $count = $act();
        } catch (InteractionRefused $refusal) {
            throw $refusal->toValidationException($field);
        }

        return response()->json(new ReactionStateData($count, $reacted));
    }
}
