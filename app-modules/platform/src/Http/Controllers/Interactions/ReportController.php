<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Interactions;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Platform\Actions\Interactions\ReportComment;
use Konventix\Platform\Actions\Interactions\ReportSubject;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\Interactions\ReportInput;
use Konventix\Platform\Http\Controllers\Interactions\Concerns\ResolvesComment;
use Konventix\Platform\Interactions\InteractionRefused;
use Konventix\Platform\Interactions\Subjects;

/**
 * Reports on a subject or a comment (ADR-0076). Answers 204; a refusal is a
 * 422 on `note` when the note is too long, else on `reason`.
 */
final class ReportController
{
    use ResolvesComment;

    public function subject(Request $request, string $module, string $type, string $id, Subjects $subjects, ActionDispatcher $dispatcher): Response
    {
        $subject = $subjects->resolve($module, $type, $id, $request->user());
        $input = ReportInput::validateAndCreate($request->all());

        try {
            $dispatcher->dispatch(ReportSubject::class, $subject, $request->user(), $input->reason, $input->note);
        } catch (InteractionRefused $refusal) {
            throw $refusal->toValidationException($this->field($input));
        }

        return response()->noContent();
    }

    public function comment(Request $request, string $comment, ActionDispatcher $dispatcher): Response
    {
        [$model, $subject] = $this->resolveComment($request, $comment);
        $input = ReportInput::validateAndCreate($request->all());

        try {
            $dispatcher->dispatch(ReportComment::class, $model, $subject, $request->user(), $input->reason, $input->note);
        } catch (InteractionRefused $refusal) {
            throw $refusal->toValidationException($this->field($input));
        }

        return response()->noContent();
    }

    private function field(ReportInput $input): string
    {
        return $input->note !== null && mb_strlen($input->note) > ReportInput::MAX_NOTE ? 'note' : 'reason';
    }
}
