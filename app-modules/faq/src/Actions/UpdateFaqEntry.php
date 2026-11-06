<?php

declare(strict_types=1);

namespace Konventix\Faq\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Edits a question; publishing is the `published` flag. A blank slug keeps the
 * current one. A different `categoryId` moves the question to the end of that
 * category, which must belong to the same brand.
 */
final class UpdateFaqEntry implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

    public function handle(FaqEntry $entry, FaqEntryInput $input): FaqEntry
    {
        $brandId = (string) $entry->getAttributes()['brand_id'];

        return DB::transaction(function () use ($entry, $input, $brandId): FaqEntry {
            $this->slugs->lock($brandId);

            $locked = FaqEntry::withoutBrandScope()->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();
            $wasPublished = $locked->isPublished();
            $previousAnswer = $locked->answer;
            $requested = $input->slug === null ? '' : trim($input->slug);
            $question = trim($input->question);

            $locked->fill([
                'question' => $question,
                'slug' => $requested === '' ? $locked->slug : $this->slugs->resolve($brandId, $requested, $question, 'frage', exceptEntryId: (string) $locked->getKey()),
                'answer' => trim($input->answer),
                'visibility' => $input->visibility,
            ]);

            $target = $input->categoryId;
            $attributes = ['published_at' => $this->publishedAt($input->published, $locked->published_at)];

            if ($target !== null && $target !== $locked->category_id) {
                $targetRow = FaqCategory::withoutBrandScope()->forBrand($brandId)->whereKey($target)->lockForUpdate()->first();

                if ($targetRow === null) {
                    // A category that exists elsewhere is a wrong pick; one that exists nowhere was deleted meanwhile.
                    throw ValidationException::withMessages(['categoryId' => FaqCategory::withoutBrandScope()->whereKey($target)->exists()
                        ? __('Pick a category of this brand.')
                        : __('This category was deleted meanwhile. Reload the page and try again.')]);
                }

                $siblings = FaqEntry::withoutBrandScope()->where('category_id', $target);
                $attributes['category_id'] = $target;
                $attributes['position'] = $siblings->clone()->exists() ? 1 + (int) $siblings->max('position') : 0;
            }

            $locked->forceFill($attributes)->save();

            $this->usages->sync($locked, $previousAnswer);

            $this->announceWrite('entry', $locked, created: false, wasPublished: $wasPublished, isPublished: $input->published);

            return $locked;
        });
    }
}
