<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Gallery\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Queries\GalleriesQuery;
use Konventix\Gallery\Queries\PageEditorGalleriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The page brand's galleries for the two block editors: Platform's editor
 * context knows nothing of galleries and must not, so the editors fetch this
 * once. Anyone who composes pages or manages galleries may ask — two Queries,
 * one builder: gallery managers first, then Platform's page-editor capability;
 * a person holding neither gets the dispatcher's refusal (403). A brand
 * outside the scope or with Gallery off answers an empty list rather than a
 * 404, because the editor only needs "nothing to pick".
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class GalleryChoicesController
{
    use ScopesToOperator;

    public function __invoke(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brandIds = $this->operatorBrandIds();

        try {
            $rows = $dispatcher->query(GalleriesQuery::class, $brandIds);
        } catch (AuthorizationDenied) {
            $rows = $dispatcher->query(PageEditorGalleriesQuery::class, $brandIds);
        }

        $brandId = $request->string('brand')->toString();

        if ($brandId === '' || ! in_array($brandId, $brandIds, true)) {
            return response()->json([]);
        }

        $choices = $rows
            ->where('brand_id', $brandId)
            ->orderBy('name')
            ->get()
            ->map(fn (Gallery $gallery): array => [
                'id' => $gallery->id,
                'name' => $gallery->name,
                'state' => $gallery->state->value,
                'visibility' => $gallery->visibility->value,
            ])
            ->values()
            ->all();

        return response()->json($choices);
    }
}
