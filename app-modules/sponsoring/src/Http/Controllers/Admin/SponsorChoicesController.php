<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Sponsoring\Data\SponsorOptionData;
use Konventix\Sponsoring\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Sponsoring\Models\Sponsor;
use Konventix\Sponsoring\Queries\PageEditorSponsorsQuery;
use Konventix\Sponsoring\Queries\SponsorsQuery;

/**
 * The page brand's sponsors for the two block editors: Platform's editor
 * context knows nothing of sponsors and must not, so the editors fetch this
 * once. Anyone who composes pages or manages sponsors may ask — two Queries,
 * one builder: sponsor managers first, then Platform's page-editor capability;
 * a person holding neither gets the dispatcher's refusal (403). A brand
 * outside the scope or with Sponsoring off answers an empty list rather than
 * a 404, because the editor only needs "nothing to pick". Inactive sponsors
 * are listed too, so the editor can say why a picked one shows nothing.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class SponsorChoicesController
{
    use ScopesToOperator;

    public function __invoke(Request $request, ActionDispatcher $dispatcher, MediaLibrary $library): JsonResponse
    {
        $brandIds = $this->operatorBrandIds();

        try {
            $rows = $dispatcher->query(SponsorsQuery::class, $brandIds);
        } catch (AuthorizationDenied) {
            $rows = $dispatcher->query(PageEditorSponsorsQuery::class, $brandIds);
        }

        $brandId = $request->string('brand')->toString();

        if ($brandId === '' || ! in_array($brandId, $brandIds, true)) {
            return response()->json([]);
        }

        $choices = $rows
            ->forBrand($brandId)
            ->orderBy('name')
            ->get()
            ->map(fn (Sponsor $sponsor): array => SponsorOptionData::ofModel($sponsor, $library)->toArray())
            ->values()
            ->all();

        return response()->json($choices);
    }
}
