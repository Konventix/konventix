<?php

declare(strict_types=1);

namespace Konventix\Faq\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Faq\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Faq\Data\FaqEntryInput;
use Konventix\Faq\Data\FaqEntryUpsertData;
use Konventix\Faq\Enums\Permission;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Faq\Support\FaqImageUploads;
use Konventix\Faq\Support\FaqMarkdown;
use Konventix\Faq\Support\FaqPageCache;
use Konventix\Faq\Support\FaqSlugs;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Models\Brand;
use Throwable;

/**
 * The token API's create-or-update of a question by the importer's
 * `reference`, with its images. Everything is validated before a file is
 * stored; a typed slug that another row holds is refused (the old Eventula
 * anchors must survive), while the row's own slug on a re-run is fine.
 * `$dryRun` stores no file: the API's rollback cannot take one back.
 */
final class UpsertFaqEntry implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public function __construct(
        private readonly CreateFaqEntry $create,
        private readonly UpdateFaqEntry $update,
        private readonly FaqImageUploads $uploads,
        private readonly FaqSlugs $slugs,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageEntries;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnBrand($actor, $arguments[0] instanceof Brand ? (string) $arguments[0]->getKey() : '');
    }

    /**
     * @return array{entry: FaqEntry, created: bool, images: array<string, string>}
     */
    public function handle(Brand $brand, FaqEntryUpsertData $data, bool $dryRun = false): array
    {
        $brandId = (string) $brand->getKey();

        $category = FaqCategory::withoutBrandScope()->forBrand($brandId)->where('reference', $data->categoryReference)->first();

        if ($category === null) {
            throw ValidationException::withMessages(['categoryReference' => __('Unknown category reference.')]);
        }

        $this->assertPlaceholdersCovered($data);
        $decoded = $this->uploads->decode($data->images, $data->reference);

        return DB::transaction(function () use ($brandId, $data, $category, $decoded, $dryRun): array {
            // Same order as the console Actions (advisory slug lock, then the row), so an
            // import and a console edit of one row cannot deadlock.
            $this->slugs->lock($brandId);
            $existing = FaqEntry::withoutBrandScope()->forBrand($brandId)->where('reference', $data->reference)->lockForUpdate()->first();
            // Every refusal that does not need a file comes first: a slug 422 is routine
            // and must not leave images behind.

            if ($data->slug !== null && $data->slug !== '' && $this->slugs->isTaken($brandId, $data->slug, exceptEntryId: $existing === null ? null : (string) $existing->getKey())) {
                throw ValidationException::withMessages(['slug' => __('This address is already used by another category or question of this brand.')]);
            }

            try {
                $mediaIds = $this->uploads->store($brandId, $data->reference, $decoded, $dryRun);

                $input = new FaqEntryInput(
                    $data->question,
                    $data->slug,
                    FaqMarkdown::replaceImagePlaceholders($data->answer, $mediaIds),
                    $data->visibility,
                    $data->published,
                    $category->getKey(),
                );

                $entry = $existing === null
                    ? $this->create->handle($category, $input, $data->reference)
                    : $this->update->handle($existing, $input);

                // The importer fixes the order; the console Actions append, so write it explicitly.
                $entry->forceFill(['position' => $data->position])->save();
                FaqPageCache::invalidate($brandId);
            } catch (Throwable $e) {
                $this->uploads->discard();

                throw $e;
            }

            return ['entry' => $entry->refresh(), 'created' => $existing === null, 'images' => $mediaIds];
        });
    }

    /**
     * An `image:<name>` placeholder needs its `images[]` entry; checked on the
     * input, before any file is stored.
     */
    private function assertPlaceholdersCovered(FaqEntryUpsertData $data): void
    {
        // Every `](image:` must be a plain `image:<name>)` (no title) naming an uploaded image.
        $opened = preg_match_all('/\]\(image:/', $data->answer);
        preg_match_all(FaqMarkdown::IMAGE_PLACEHOLDER, $data->answer, $matches);
        $names = array_map(static fn ($image): string => $image->name, $data->images);

        if ($opened !== count($matches[1]) || array_diff($matches[1], $names) !== []) {
            throw ValidationException::withMessages(['answer' => __('The answer names an image that is not in images.')]);
        }
    }
}
