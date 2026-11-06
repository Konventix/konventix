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
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * A new category at the end of the brand's list (D-FAQ-01). The brand comes
 * from the caller, which checked it against the console scope. A taken slug
 * is refused (422), for the console and the importer alike.
 */
final class CreateFaqCategory implements AuthorizesRows, AuthorizingAction, DryRunSafe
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
        return $this->mayActOnBrand($actor, (string) ($arguments[0] ?? ''));
    }

    public function handle(string $brandId, FaqCategoryInput $input, ?string $reference = null): FaqCategory
    {
        return DB::transaction(function () use ($brandId, $input, $reference): FaqCategory {
            $this->slugs->lock($brandId);

            $title = trim($input->title);
            $category = new FaqCategory([
                'title' => $title,
                'slug' => $this->slugs->resolve($brandId, $input->slug, $title, 'kategorie'),
                'description' => $this->blankToNull($input->description),
            ]);
            $category->brand_id = $brandId;

            $existing = FaqCategory::withoutBrandScope()->forBrand($brandId);
            $category->forceFill([
                'position' => $existing->clone()->exists() ? 1 + (int) $existing->max('position') : 0,
                'published_at' => $this->publishedAt($input->published, null),
                'reference' => $reference,
            ])->save();

            $this->announceWrite('category', $category, created: true, wasPublished: false, isPublished: $input->published);

            return $category;
        });
    }

    private function blankToNull(?string $text): ?string
    {
        $text = $text === null ? '' : trim($text);

        return $text === '' ? null : $text;
    }
}
