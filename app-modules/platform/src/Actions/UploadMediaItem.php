<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Illuminate\Http\UploadedFile;
use Konventix\Platform\Actions\Concerns\ChecksConsoleScope;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\MediaItemUploaded;
use Konventix\Platform\Media\StoreMediaUpload;
use Konventix\Platform\Models\MediaItem;

/**
 * A file uploaded to a brand's media library from the console (step-5
 * R57): the operation the console performs; `Media\StoreMediaUpload` is the
 * storage service it — and FAQ and Identity — use. The brand comes from the
 * request (`VisibleBrand`), never the ambient context (ADR-0029).
 *
 * Also the token API's `POST brands/{brand}/media`, so the capability, the
 * brand reach and the audit entry (`MediaItemUploaded`) are the same for both.
 * It writes a file, which a dry run's rollback cannot take back, so the route
 * is not `dryRunSafe` and a dry run is refused before it gets here.
 */
final class UploadMediaItem implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleScope;

    public function __construct(private readonly StoreMediaUpload $uploads) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageMedia;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $brandId = $arguments['brandId'] ?? $arguments[0] ?? null;

        return $this->mayActOnBrand($actor, is_string($brandId) ? $brandId : null);
    }

    public function handle(string $brandId, UploadedFile $file, ?string $altText, ?string $uploadedByUserId): MediaItem
    {
        $item = $this->uploads->handle(
            brandId: $brandId,
            file: $file,
            altText: $altText,
            uploadedByUserId: $uploadedByUserId,
        );

        AfterCommit::dispatch(new MediaItemUploaded((string) $item->getKey(), $brandId, $item->mime_type, (int) $item->size_bytes));

        return $item;
    }
}
