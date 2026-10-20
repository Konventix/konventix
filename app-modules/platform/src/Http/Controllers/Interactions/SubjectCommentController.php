<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Interactions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Actions\Interactions\PostComment;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\Interactions\PostCommentInput;
use Konventix\Platform\Interactions\InteractionRefused;
use Konventix\Platform\Interactions\InteractionsReader;
use Konventix\Platform\Interactions\Subjects;

/**
 * `GET|POST /interactions/{module}/{type}/{id}/comments` (ADR-0076): the
 * thread of any registered subject. Reading needs only `canView`; posting
 * needs an account (route `auth`) and `canInteract`.
 */
final class SubjectCommentController
{
    public function index(Request $request, string $module, string $type, string $id, Subjects $subjects, InteractionsReader $reader): JsonResponse
    {
        $subject = $subjects->resolve($module, $type, $id, $request->user());
        $cursor = $request->query('cursor');

        return response()->json($reader->commentPage($subject, $request->user(), is_string($cursor) ? $cursor : null));
    }

    public function store(Request $request, string $module, string $type, string $id, Subjects $subjects, ActionDispatcher $dispatcher, InteractionsReader $reader): JsonResponse
    {
        $subject = $subjects->resolve($module, $type, $id, $request->user());
        $input = PostCommentInput::validateAndCreate($request->all());

        try {
            $comment = $dispatcher->dispatch(PostComment::class, $subject, $request->user(), $input->body);
        } catch (InteractionRefused $refusal) {
            throw $refusal->toValidationException('body');
        }

        return response()->json($reader->presentComment($comment, $subject, $request->user()), 201);
    }
}
