<?php

declare(strict_types=1);

namespace Konventix\Faq\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Faq\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Faq\Actions\Concerns\WritesFaqContent;
use Konventix\Faq\Data\FaqEntryInput;
use Konventix\Faq\Enums\Permission;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Faq\Support\FaqMediaUsages;
use Konventix\Faq\Support\FaqSlugs;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * A new question at the end of `$category` (D-FAQ-01). `$strictSlug` false is
 * the importer's: a taken anchor gets a suffix instead of a refusal.
 */
final class CreateFaqEntry implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use WritesFaqContent;

    public function __construct(private readonly FaqSlugs $slugs, private readonly FaqMediaUsages $usages) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageEntries;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(FaqCategory $category, FaqEntryInput $input, ?string $reference = null, bool $strictSlug = true): FaqEntry
    {
        $brandId = (string) $category->getAttributes()['brand_id'];

        return DB::transaction(function () use ($category, $input, $reference, $strictSlug, $brandId): FaqEntry {
            $this->slugs->lock($brandId);

            $question = trim($input->question);
            $entry = new FaqEntry([
                'question' => $question,
                'slug' => $this->slugs->resolve($brandId, $input->slug, $question, 'frage', $strictSlug),
                'answer' => trim($input->answer),
                'visibility' => $input->visibility,
            ]);
            $entry->brand_id = $brandId;
            $entry->category_id = $category->getKey();

            $siblings = FaqEntry::withoutBrandScope()->where('category_id', $category->getKey());
            $entry->forceFill([
                'position' => $siblings->clone()->exists() ? 1 + (int) $siblings->max('position') : 0,
                'published_at' => $this->publishedAt($input->published, null),
                'reference' => $reference,
            ])->save();

            $this->usages->sync($entry, '');

            $this->announceWrite('entry', $entry, created: true, wasPublished: false, isPublished: $input->published);

            return $entry;
        });
    }
}
