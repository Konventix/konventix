<?php

declare(strict_types=1);

namespace Konventix\Faq\Actions\Concerns;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Konventix\Faq\Events\FaqContentChanged;
use Konventix\Faq\Support\FaqPageCache;
use Konventix\Platform\Authorization\AfterCommit;

/**
 * What every FAQ write ends with: the audited event, dispatched at the
 * outermost commit as the acting actor (so a refused or rolled-back write
 * announces nothing), and the bump of the brand's help-page cache scope.
 */
trait WritesFaqContent
{
    private function publishedAt(bool $published, ?CarbonInterface $current): ?CarbonInterface
    {
        return $published ? ($current ?? now()) : null;
    }

    /**
     * Announces one change to `$row`: its id and anchor go into the audit row.
     *
     * @param  'category'|'entry'  $subject
     * @param  'created'|'updated'|'deleted'|'published'|'unpublished'|'reordered'  $change
     */
    private function announce(string $subject, string $change, Model $row): void
    {
        $attributes = $row->getAttributes();
        $brandId = (string) $attributes['brand_id'];

        AfterCommit::dispatch(new FaqContentChanged($subject, $change, (string) $row->getKey(), $brandId, (string) ($attributes['slug'] ?? '')));
        FaqPageCache::invalidate($brandId);
    }

    /**
     * created|updated plus the publish transition, as separate audit rows.
     *
     * @param  'category'|'entry'  $subject
     */
    private function announceWrite(string $subject, Model $row, bool $created, bool $wasPublished, bool $isPublished): void
    {
        $this->announce($subject, $created ? 'created' : 'updated', $row);

        if ($wasPublished !== $isPublished) {
            $this->announce($subject, $isPublished ? 'published' : 'unpublished', $row);
        }
    }

    /**
     * A reorder changes no row's own fields, so its event names the list: the
     * brand (categories) or the category (entries).
     *
     * @param  'category'|'entry'  $subject
     */
    private function announceReorder(string $subject, string $listId, string $brandId): void
    {
        AfterCommit::dispatch(new FaqContentChanged($subject, 'reordered', $listId, $brandId, ''));
        FaqPageCache::invalidate($brandId);
    }
}
