<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Actions\Concerns\StoresBadgePdf;
use Konventix\Admission\Events\AdmissionActionRecorded;
use Konventix\Admission\Models\BadgeRule;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\Brand;

/**
 * The brand's A6 badge PDF (#759, D-BDG-14, D-BDG-18): uploaded or removed by
 * the operator only, like the brand's other badge rules
 * (`platform.manage-brands`, inside the console scope). `null` removes it.
 * Audited with the media id, never the file's content.
 */
final class SetBrandBadgePdf implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use StoresBadgePdf;

    public static function capability(): BackedEnum
    {
        return Permission::ManageBrands;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $brand = $arguments[0] ?? null;

        return $brand instanceof Brand && $this->mayActOnBrand($actor, (string) $brand->getKey());
    }

    /**
     * @throws ValidationException
     */
    public function handle(Brand $brand, ?UploadedFile $file, ?string $userId): void
    {
        $brandId = (string) $brand->getKey();
        $key = BadgeRule::keyFor(BadgeRule::BRAND);

        DB::transaction(function () use ($brandId, $key, $file, $userId): void {
            $mediaId = null;

            if ($file === null) {
                $this->removePdf($brandId, $key);
            } else {
                $mediaId = $this->storePdf($brandId, BadgeRule::BRAND, $key, null, $file, $userId);
            }

            AfterCommit::dispatch(new AdmissionActionRecorded($file === null ? 'admission.badge-pdf-removed' : 'admission.badge-pdf-set', $brandId, $brandId, [
                'level' => 'brand',
                'media_id' => $mediaId,
            ]));
        });
    }
}
