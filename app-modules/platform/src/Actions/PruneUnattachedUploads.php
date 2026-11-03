<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Media\ProtectedMedia;
use Konventix\Platform\Media\UploadReferences;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\MediaUsage;
use Throwable;

/**
 * Deletes protected uploads nobody ever attached once they are older than a
 * grace period (#426). An upload a person made and then never attached to
 * anything otherwise lives until the person is erased (`ProtectedMedia::
 * deleteUnclaimedUploadsBy()`, R-PF6); this gives it a lifetime.
 *
 * An item is deleted only when every one of these holds, so the sweep can
 * never take something a module still shows:
 *
 * - it is `protected` (public and library media are never touched);
 * - it is older than the grace period (an upload is stored before the
 *   module's row that will carry it, so a young one is merely in flight);
 * - it has no `MediaUsage` row from any module;
 * - no tagged {@see UploadReferences} reports a row of its own carrying it,
 *   and none threw (an unanswered question is a "yes").
 *
 * Chunked by id, so a backlog is walked in constant memory and a run killed
 * half-way resumes where the data says. Idempotent: a second run finds
 * nothing. A dry run counts what a real one would delete and touches nothing.
 *
 * ADR-0015 step 2: dispatched by `media:prune-unattached` as
 * `platform:prune-unattached-uploads` (`SystemOnly`).
 */
final class PruneUnattachedUploads implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public const int CHUNK = 200;

    public function __construct(private readonly ProtectedMedia $media) {}

    /**
     * @return array{candidates: int, deleted: int, referenced: int, failed: int}
     */
    public function handle(int $graceDays, bool $dryRun = false): array
    {
        $cutoff = CarbonImmutable::now()->subDays(max(0, $graceDays));
        /** @var list<UploadReferences> $referrers */
        $referrers = iterator_to_array(app()->tagged(UploadReferences::TAG), false);
        $counts = ['candidates' => 0, 'deleted' => 0, 'referenced' => 0, 'failed' => 0];

        MediaItem::withoutBrandScope()
            ->where('access', MediaAccess::Protected->value)
            ->where('created_at', '<', $cutoff)
            ->whereNotExists(fn ($usage) => $usage
                ->selectRaw('1')
                ->from((new MediaUsage)->getTable())
                ->whereColumn('media_item_id', (new MediaItem)->getQualifiedKeyName()))
            ->chunkById(self::CHUNK, function ($items) use ($referrers, $dryRun, &$counts): void {
                foreach ($items as $item) {
                    $counts['candidates']++;

                    if ($this->isReferenced($referrers, $item->id, (string) $item->brand_id)) {
                        $counts['referenced']++;

                        continue;
                    }

                    if ($dryRun) {
                        $counts['deleted']++;

                        continue;
                    }

                    try {
                        $this->media->delete($item->id);
                        $counts['deleted']++;
                    } catch (Throwable $exception) {
                        $counts['failed']++;
                        Log::warning('An unattached upload could not be deleted.', ['media_id' => $item->id, 'reason' => $exception::class]);
                    }
                }
            });

        Log::info($dryRun ? 'Unattached uploads counted (dry run).' : 'Unattached uploads pruned.', [...$counts, 'grace_days' => $graceDays, 'dry_run' => $dryRun]);

        return $counts;
    }

    /**
     * @param  list<UploadReferences>  $referrers
     */
    private function isReferenced(array $referrers, string $mediaId, string $brandId): bool
    {
        foreach ($referrers as $referrer) {
            try {
                if ($referrer->isReferenced($mediaId, $brandId)) {
                    return true;
                }
            } catch (Throwable $exception) {
                Log::warning('An upload reference check failed; the upload is kept.', ['media_id' => $mediaId, 'reason' => $exception::class]);

                return true;
            }
        }

        return false;
    }
}
