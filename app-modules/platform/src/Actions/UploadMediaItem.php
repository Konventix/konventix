<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Illuminate\Http\UploadedFile;
use Konventix\Platform\Actions\Concerns\ChecksConsoleScope;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Media\StoreMediaUpload;
use Konventix\Platform\Models\MediaItem;

/**
 * A file uploaded to a brand's media library from the console (step-5
 * R57): the operation the console performs; `Media\StoreMediaUpload` is the
 * storage service it — and FAQ and Identity — use. The brand comes from the
 * request (`VisibleBrand`), never the ambient context (ADR-0029).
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
        return $this->uploads->handle(
            brandId: $brandId,
            file: $file,
            altText: $altText,
            uploadedByUserId: $uploadedByUserId,
        );
    }
}
