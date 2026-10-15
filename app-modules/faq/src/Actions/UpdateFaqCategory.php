<?php

declare(strict_types=1);

namespace Konventix\Faq\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Faq\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Faq\Actions\Concerns\WritesFaqContent;
use Konventix\Faq\Data\FaqCategoryInput;
use Konventix\Faq\Enums\Permission;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Support\FaqSlugs;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Edits a category; publishing is the `published` flag (the first publication
 * date is kept while it stays published). A blank slug keeps the current one.
 */
final class UpdateFaqCategory implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use WritesFaqContent;

    public function __construct(private readonly FaqSlugs $slugs) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageEntries;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(FaqCategory $category, FaqCategoryInput $input, bool $strictSlug = true): FaqCategory
    {
        $brandId = (string) $category->getAttributes()['brand_id'];

        return DB::transaction(function () use ($category, $input, $strictSlug, $brandId): FaqCategory {
            $this->slugs->lock($brandId);

            $locked = FaqCategory::withoutBrandScope()->whereKey($category->getKey())->lockForUpdate()->firstOrFail();
            $wasPublished = $locked->isPublished();
            $requested = $input->slug === null ? '' : trim($input->slug);
            $description = $input->description === null ? '' : trim($input->description);
            $title = trim($input->title);

            $locked->fill([
                'title' => $title,
                'slug' => $requested === '' ? $locked->slug : $this->slugs->resolve($brandId, $requested, $title, 'kategorie', $strictSlug, exceptCategoryId: (string) $locked->getKey()),
                'description' => $description === '' ? null : $description,
            ]);
            $locked->forceFill(['published_at' => $this->publishedAt($input->published, $locked->published_at)])->save();

            $this->announceWrite('category', $locked, created: false, wasPublished: $wasPublished, isPublished: $input->published);

            return $locked;
        });
    }
}
