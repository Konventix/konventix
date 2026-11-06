<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Actions\Concerns\ChecksConsoleScope;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Blocks\ValidatesBlockComposition;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\PlatformActionRecorded;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\StaticPage;

/**
 * Deletes a page and releases every media usage it held (ADR-0035) — nothing
 * else references a static page's blocks, so nothing else needs telling.
 */
final class DeleteStaticPage implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleScope;
    use ValidatesBlockComposition;

    public static function capability(): BackedEnum
    {
        return Permission::ManageStaticPages;
    }

    /** Step 5 (R64): the page's brand (a new page's brand) is in the console scope. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function __construct(private readonly MediaLibrary $media) {}

    public function handle(StaticPage $page): void
    {
        DB::transaction(function () use ($page): void {
            $ids = $this->mediaIdsIn(array_values($page->blocks?->toArray() ?? []));

            foreach ($ids as $id) {
                $this->media->releaseUsage($id, 'platform', 'static_page', $page->getKey());
            }

            $page->delete();

            AfterCommit::dispatch(new PlatformActionRecorded('platform.page-deleted', (string) $page->getKey(), (string) $page->brand_id, ['slug' => $page->slug]));
        });
    }
}
