<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Gallery\Models\Gallery;
use Konventix\Platform\Enums\Permission as PlatformPermission;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The page brand's galleries for the "Galleries" block editor: Platform's
 * editor context knows nothing of galleries, so the editor fetches this once.
 * Anyone who composes pages or manages galleries may ask; a brand outside the
 * scope or with Gallery off answers an empty list rather than a 404. Drafts
 * and restricted galleries are listed with their state, so the editor can say
 * why a pick may show nothing.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class GalleryChoicesController
{
    use ScopesToOperator;

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(Gate::any([Permission::ManageGalleries->value, PlatformPermission::ManageStaticPages->value]), 403);

        $brandId = $request->string('brand')->toString();

        if ($brandId === '' || ! in_array($brandId, $this->operatorBrandIds(), true)) {
            return response()->json([]);
        }

        $choices = Gallery::withoutBrandScope()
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
