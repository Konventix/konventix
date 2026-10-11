<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Competition\Data\CompetitionChoiceData;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Competition\Queries\BrandCompetitionsQuery;
use Konventix\Competition\Queries\PageEditorCompetitionsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The page brand's competitions for the "Competition prizes" block editor
 * (competition sponsors and prizes design §5): Platform's editor context
 * knows no competitions and must not, so the editor fetches this once.
 * Anyone who sees competitions or composes pages may ask — two Queries, the
 * Competition one first; a person holding neither gets the dispatcher's 403.
 * A brand outside the scope or with Competition off answers an empty list:
 * the editor only needs "nothing to pick". Drafts are listed; the editor
 * says they render nothing.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class CompetitionChoicesController
{
    use ScopesToOperator;

    public function __invoke(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brandIds = $this->operatorBrandIds();

        try {
            $rows = $dispatcher->query(BrandCompetitionsQuery::class, $brandIds);
        } catch (AuthorizationDenied) {
            $rows = $dispatcher->query(PageEditorCompetitionsQuery::class, $brandIds);
        }

        $brandId = $request->string('brand')->toString();

        if ($brandId === '' || ! in_array($brandId, $brandIds, true)) {
            return response()->json([]);
        }

        $choices = CompetitionChoiceData::listOf($rows->forBrand($brandId)->orderBy('name')->get());

        return response()->json(array_map(static fn (CompetitionChoiceData $choice): array => $choice->toArray(), $choices));
    }
}
