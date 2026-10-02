<?php

declare(strict_types=1);

namespace Konventix\Platform\Interactions;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Platform\Brands\BrandContext;

/**
 * Turns a URL's `{module}/{type}/{id}` into a {@see Subject}, or a 404:
 * unknown type, module off for the brand, unknown id, or a viewer who may
 * not see it — four answers that must look the same (D-GAL-02, spec §3).
 */
final class Subjects
{
    public function __construct(private readonly SubjectTypeRegistry $registry) {}

    public function resolve(string $module, string $type, string $id, ?Authenticatable $viewer): Subject
    {
        $brandId = app(BrandContext::class)->id();
        abort_if($brandId === null, 404);

        $subjectType = $this->registry->forBrand($module, $type, $brandId);

        abort_if($subjectType === null || ! $subjectType->exists($id) || ! $subjectType->canView($viewer, $id), 404);

        return new Subject($subjectType, $id, $brandId);
    }

    /**
     * The console's door (no viewer, no ambient brand): the brand comes from
     * the stored rows. Null when the type is unknown or its module is off.
     */
    public function forModeration(string $module, string $type, string $id, string $brandId): ?Subject
    {
        $subjectType = $this->registry->forBrand($module, $type, $brandId);

        return $subjectType === null ? null : new Subject($subjectType, $id, $brandId);
    }
}
