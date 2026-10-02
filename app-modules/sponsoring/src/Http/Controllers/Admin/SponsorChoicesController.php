<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Konventix\Platform\Enums\Permission as PlatformPermission;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Sponsoring\Data\SponsorOptionData;
use Konventix\Sponsoring\Enums\Permission;
use Konventix\Sponsoring\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * The page brand's sponsors for the two block editors: Platform's editor
 * context knows nothing of sponsors and must not, so the editors fetch this
 * once. Anyone who composes pages or manages sponsors may ask; a brand
 * outside the scope or with Sponsoring off answers an empty list rather than
 * a 404, because the editor only needs "nothing to pick". Inactive sponsors
 * are listed too, so the editor can say why a picked one shows nothing.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class SponsorChoicesController
{
    use ScopesToOperator;

    public function __invoke(Request $request, MediaLibrary $library): JsonResponse
    {
        abort_unless(Gate::any([Permission::ManageSponsors->value, PlatformPermission::ManageStaticPages->value]), 403);

        $brandId = $request->string('brand')->toString();

        if ($brandId === '' || ! in_array($brandId, $this->operatorBrandIds(), true)) {
            return response()->json([]);
        }

        $choices = Sponsor::withoutBrandScope()
            ->forBrand($brandId)
            ->orderBy('name')
            ->get()
            ->map(fn (Sponsor $sponsor): array => SponsorOptionData::ofModel($sponsor, $library)->toArray())
            ->values()
            ->all();

        return response()->json($choices);
    }
}
