<?php

declare(strict_types=1);

namespace Konventix\Faq\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Faq\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Faq\Data\FaqCategoryInput;
use Konventix\Faq\Data\FaqCategoryUpsertData;
use Konventix\Faq\Enums\Permission;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Support\FaqPageCache;
use Konventix\Faq\Support\FaqSlugs;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Models\Brand;

/**
 * The token API's create-or-update of a category by the importer's
 * `reference`. It composes the console Actions (one writer); a typed slug that
 * another row holds is refused, because the old page anchors must survive.
 */
final class UpsertFaqCategory implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public function __construct(private readonly CreateFaqCategory $create, private readonly UpdateFaqCategory $update, private readonly FaqSlugs $slugs) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageEntries;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnBrand($actor, $arguments[0] instanceof Brand ? (string) $arguments[0]->getKey() : '');
    }

    /**
     * @return array{category: FaqCategory, created: bool}
     */
    public function handle(Brand $brand, FaqCategoryUpsertData $data): array
    {
        $brandId = (string) $brand->getKey();

        return DB::transaction(function () use ($brandId, $data): array {
            // Same order as the console Actions (advisory slug lock, then the row).
            $this->slugs->lock($brandId);
            $existing = FaqCategory::withoutBrandScope()->forBrand($brandId)->where('reference', $data->reference)->lockForUpdate()->first();
            $input = new FaqCategoryInput($data->title, $data->slug, $data->description, $data->published);

            $category = $existing === null
                ? $this->create->handle($brandId, $input, $data->reference)
                : $this->update->handle($existing, $input);

            // The importer fixes the order; the console Actions append, so write it explicitly.
            $category->forceFill(['position' => $data->position])->save();
            FaqPageCache::invalidate($brandId);

            return ['category' => $category->refresh(), 'created' => $existing === null];
        });
    }
}
