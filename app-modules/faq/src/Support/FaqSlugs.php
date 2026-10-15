<?php

declare(strict_types=1);

namespace Konventix\Faq\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;

/**
 * D-FAQ-03: a slug is the page anchor of a category or a question, so it is
 * unique per brand across both tables and never one of the ids the page
 * itself uses. Called inside the write's transaction after `lock()`: the
 * advisory lock serialises every FAQ slug decision of one brand, which is the
 * only way two concurrent creates in different tables cannot both pass.
 */
final class FaqSlugs
{
    /** Ids the help page uses itself; an anchor with one of these names would scroll to the wrong element. */
    private const array RESERVED = ['main-content', 'faq-search', 'faq-results'];

    private const int MAX_LENGTH = 140;

    public static function slugify(string $text, string $fallback): string
    {
        $slug = trim(Str::limit(Str::slug($text), self::MAX_LENGTH, ''), '-');

        return $slug === '' ? $fallback : $slug;
    }

    public function lock(string $brandId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['faq-slugs:'.$brandId]);
    }

    public function isTaken(string $brandId, string $slug, ?string $exceptCategoryId = null, ?string $exceptEntryId = null): bool
    {
        if (in_array($slug, self::RESERVED, true)) {
            return true;
        }

        $categories = FaqCategory::withoutBrandScope()->forBrand($brandId)->where('slug', $slug)
            ->when($exceptCategoryId !== null, fn ($query) => $query->whereKeyNot($exceptCategoryId))
            ->select('id');
        $entries = FaqEntry::withoutBrandScope()->forBrand($brandId)->where('slug', $slug)
            ->when($exceptEntryId !== null, fn ($query) => $query->whereKeyNot($exceptEntryId))
            ->select('id');

        return DB::query()->fromSub($categories->unionAll($entries), 'taken')->exists();
    }

    public function unique(string $base, string $brandId, ?string $exceptCategoryId = null, ?string $exceptEntryId = null): string
    {
        $candidate = $base;

        for ($n = 2; $this->isTaken($brandId, $candidate, $exceptCategoryId, $exceptEntryId); $n++) {
            $candidate = Str::limit($base, self::MAX_LENGTH - strlen("-{$n}"), '')."-{$n}";
        }

        return $candidate;
    }

    /**
     * The slug to store. Blank -> generated from `$source` with a suffix on
     * clash. Typed -> must be free (`$strict`, the console) or is made free
     * with a suffix (`!$strict`, the importer: a re-run keeps its own slug
     * because the row itself is excepted).
     */
    public function resolve(string $brandId, ?string $requested, string $source, string $fallback, bool $strict, ?string $exceptCategoryId = null, ?string $exceptEntryId = null): string
    {
        $requested = $requested === null ? '' : trim($requested);

        if ($requested === '') {
            return $this->unique(self::slugify($source, $fallback), $brandId, $exceptCategoryId, $exceptEntryId);
        }

        if (! $this->isTaken($brandId, $requested, $exceptCategoryId, $exceptEntryId)) {
            return $requested;
        }

        if ($strict) {
            throw ValidationException::withMessages(['slug' => __('This address is already used by another category or question of this brand.')]);
        }

        return $this->unique($requested, $brandId, $exceptCategoryId, $exceptEntryId);
    }
}
