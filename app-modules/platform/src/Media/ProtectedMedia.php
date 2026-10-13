<?php

declare(strict_types=1);

namespace Konventix\Platform\Media;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Platform\Caching\RequestMemo;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\MediaUsage;
use Konventix\Platform\Storage\DiskResolver;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The media library's door for media whose readers are decided per request
 * (ADR-0077, D-GAL-05/06). Items live on the brand's media disk under
 * `{brand}/protected/{40 random chars}/{ulid}.{ext}`: a key that was never
 * handed out cannot be fetched from a public bucket either, and `rekey()`
 * moves an item to a fresh segment so keys handed out while it was public
 * stop answering. Consumers hold the ULID only, like every library item.
 *
 * The original and its variants sit in two different random segments: a
 * variant key (which a public gallery hands out, as a bucket URL on a
 * `public_direct` disk) says nothing about where the original is, and the
 * original — the camera file with its EXIF and GPS — is never served by the
 * library either (`MediaFileController`, `MediaLibrary`). Only an
 * authorised console download reaches it. Items written before this split
 * shared one segment; `renderVariants()` and `rekey()` separate them, and
 * no deployment held gallery media before the split (0.19.0).
 *
 * No client file name is stored or sent: the row carries a neutral
 * `image.{ext}`, and a module that keeps a sanitised name of its own passes
 * it to `respond()` for an authorised download.
 *
 * Resolved per request (it carries the scoped `DiskResolver`).
 */
final class ProtectedMedia
{
    public function __construct(private readonly DiskResolver $disks, private readonly ImageRenderer $renderer) {}

    public static function keyFor(string $brandId, string $extension): string
    {
        return sprintf('%s/protected/%s/%s.%s', $brandId, Str::lower(Str::random(40)), Str::lower((string) Str::ulid()), $extension);
    }

    public function store(string $brandId, UploadedFile $file, MediaAccess $access, ?string $uploadedByUserId): string
    {
        $disk = $this->disks->mediaDiskNameFor($brandId);
        // From the detected type, never the client's file name: a `public`
        // item on a public_direct disk must not get a .svg/.html object key.
        $extension = match ($file->getMimeType()) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            default => 'bin',
        };
        $path = self::keyFor($brandId, $extension);

        $this->disks->filesystem($disk)->putFileAs(dirname($path), $file, basename($path));

        $item = new MediaItem([
            'disk' => $disk,
            'path' => $path,
            'original_filename' => 'image.'.$extension,
            'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
            'size_bytes' => (int) $file->getSize(),
            'alt_text' => null,
            'variants' => [],
            'uploaded_by_user_id' => $uploadedByUserId,
        ]);
        $item->forceFill(['brand_id' => $brandId, 'access' => $access, 'variants_generated_at' => null])->save();

        return $item->id;
    }

    public function captureTime(string $mediaId): ?CarbonImmutable
    {
        $item = MediaItem::withoutBrandScope()->find($mediaId);

        return $item === null ? null : $this->renderer->captureTime((string) $this->disks->filesystem($item->disk)->get($item->path));
    }

    /**
     * @param  list<VariantSpec>  $specs
     */
    public function renderVariants(string $mediaId, array $specs): bool
    {
        $item = MediaItem::withoutBrandScope()->find($mediaId);

        if ($item === null) {
            return false;
        }

        $disk = $this->disks->filesystem($item->disk);
        $rendered = $this->renderer->render((string) $disk->get($item->path), $specs);

        if ($rendered === null) {
            return false;
        }

        // Re-rendering keeps the variants' own segment; a first render, or an
        // item whose variants still share the original's segment, gets a new one.
        $previous = array_values($item->variants);
        $current = $previous === [] ? null : self::segmentOf($previous[0]);
        $segment = $current !== null && $current !== self::segmentOf($item->path) ? $current : self::freshSegment();
        $variants = [];

        foreach ($rendered as $name => $bytes) {
            $variants[$name] = self::variantKey($item->path, $segment, $name);
            $disk->put($variants[$name], $bytes);
        }

        $item->forceFill(['variants' => $variants, 'variants_generated_at' => now()])->save();

        $stale = array_values(array_diff($previous, $variants));

        if ($stale !== []) {
            $disk->delete($stale);
        }

        return true;
    }

    /**
     * @param  list<string>  $mediaIds
     */
    public function restrict(array $mediaIds): void
    {
        MediaItem::withoutBrandScope()->whereKey($mediaIds)->update(['access' => MediaAccess::Protected->value]);
        $this->forgetMemo($mediaIds);
    }

    /**
     * @param  list<string>  $mediaIds
     */
    public function release(array $mediaIds): void
    {
        MediaItem::withoutBrandScope()->whereKey($mediaIds)->update(['access' => MediaAccess::Public->value]);
        $this->forgetMemo($mediaIds);
    }

    /**
     * Make an item that was stored as plain library media fully protected:
     * `protected` access, and the original and every variant moved under
     * `{brand}/protected/{random}/…` in two different segments, so the key
     * `/media` or a public bucket once handed out stops answering (#322). The
     * access flips first: the library stops serving the item before its keys
     * move, and a crash in between leaves it restricted at keys that still
     * resolve, never public at keys that do not.
     *
     * Idempotent: an item that is already protected and keyed keeps its keys.
     * It is still checked for a stale public copy at the old library keys —
     * `rekey()` deletes them last, so a delete that failed or a crash after
     * the row moved leaves one, and nothing else would ever look for it
     * again: a public bucket keeps serving it. One `exists()` per key per
     * run buys that retry. Returns whether anything changed (a move, or a
     * stale copy removed); an unknown id is false, not an error.
     *
     * `$skipChecked` is for a sweep over many items (`competition:protect-proofs`
     * on every deploy): an item whose old keys were checked clean is then not
     * looked at again and costs no storage call (#430). An explicit call
     * leaves it false and always checks.
     */
    public function protect(string $mediaId, bool $skipChecked = false): bool
    {
        $item = MediaItem::withoutBrandScope()->find($mediaId);

        if ($item === null) {
            return false;
        }

        $keyed = self::segmentOf($item->path) !== null;

        if ($item->access === MediaAccess::Protected && $keyed) {
            // Checked clean before: no storage call again (#430).
            if ($skipChecked && $item->legacy_keys_checked_at !== null) {
                return false;
            }

            $removed = $this->deleteStaleLegacyKeys($item);
            $this->markLegacyKeysChecked($mediaId);

            return $removed;
        }

        $this->restrict([$mediaId]);

        if (! $keyed) {
            $this->rekey($mediaId);
        }

        // A throwing `rekey()` never gets here, so a failed delete of the old
        // keys is looked at again by the next run.
        $this->markLegacyKeysChecked($mediaId);

        return true;
    }

    private function markLegacyKeysChecked(string $mediaId): void
    {
        MediaItem::withoutBrandScope()->whereKey($mediaId)->update(['legacy_keys_checked_at' => now()]);
        $this->forgetMemo([$mediaId]);
    }

    /**
     * Bulk updates fire no model events, so the request's media memo
     * (`MediaLibrary`) must be dropped by hand or a just-restricted item
     * would still be served with its old access.
     *
     * @param  list<string>  $mediaIds
     */
    private function forgetMemo(array $mediaIds): void
    {
        $memo = app(RequestMemo::class);

        foreach ($mediaIds as $id) {
            $memo->forget(MediaLibrary::memoKey($id));
        }
    }

    /**
     * The access level of each of these items, keyed by id; an unknown id is
     * absent.
     *
     * @param  list<string>  $mediaIds
     * @return array<string, MediaAccess>
     */
    public function accessesOf(array $mediaIds): array
    {
        return MediaItem::withoutBrandScope()->whereKey($mediaIds)->get(['id', 'access'])
            ->mapWithKeys(static fn (MediaItem $item): array => [$item->id => $item->access])
            ->all();
    }

    /**
     * The old library keys of a protected, keyed item (`{brand}/{file}`: the
     * key with its `protected/{segment}/` stripped, for the original and each
     * variant, which is where the library kept them) that still exist: they
     * are deleted. Returns whether any was.
     */
    private function deleteStaleLegacyKeys(MediaItem $item): bool
    {
        $disk = $this->disks->filesystem($item->disk);
        $removed = false;

        foreach ([$item->path, ...array_values($item->variants)] as $key) {
            $legacy = (string) preg_replace('#/protected/[^/]+/#', '/', $key, 1);

            if ($legacy !== $key && $disk->exists($legacy)) {
                $disk->delete($legacy);
                $removed = true;
            }
        }

        return $removed;
    }

    /**
     * Copy the original and the variants to two fresh segments, point the row
     * there, then delete the old keys — a crash in between leaves the item
     * readable at its new keys and a stray old copy, never a row pointing at
     * nothing.
     */
    public function rekey(string $mediaId): void
    {
        $item = MediaItem::withoutBrandScope()->find($mediaId);

        if ($item === null) {
            return;
        }

        $disk = $this->disks->filesystem($item->disk);
        $originalSegment = self::freshSegment();
        $variantSegment = self::freshSegment();
        $path = self::inSegment($item->path, $originalSegment);
        $variants = array_map(static fn (string $key): string => self::inSegment($key, $variantSegment), $item->variants);
        $moves = [$item->path => $path, ...array_combine(array_values($item->variants), array_values($variants))];

        foreach ($moves as $from => $to) {
            if ($disk->exists($from)) {
                $disk->copy($from, $to);
            }
        }

        $item->forceFill(['path' => $path, 'variants' => $variants])->save();
        $disk->delete(array_keys($moves));
    }

    public function publicUrl(string $mediaId, string $variant): ?string
    {
        // `value()` runs the enum cast, so compare the case, not its string.
        $access = MediaItem::withoutBrandScope()->whereKey($mediaId)->value('access');

        return $access === MediaAccess::Public ? app(MediaLibrary::class)->urlFor($mediaId, $variant) : null;
    }

    /**
     * `publicUrl()` for many items in one query.
     *
     * @param  list<string>  $mediaIds
     * @return array<string, string|null>
     */
    public function publicUrls(array $mediaIds, string $variant): array
    {
        return app(MediaLibrary::class)->urlsFor($mediaIds, $variant, MediaAccess::Public);
    }

    /**
     * The stored mime type of each of these items, keyed by id; an unknown id
     * is absent. For a module that decides from the type whether it may serve
     * or move an item it only references by ULID (#322).
     *
     * @param  list<string>  $mediaIds
     * @return array<string, string>
     */
    public function mimeTypesOf(array $mediaIds): array
    {
        return MediaItem::withoutBrandScope()->whereKey($mediaIds)->pluck('mime_type', 'id')->all();
    }

    /**
     * Which of these items another module than `$module` has claimed (a
     * `MediaUsage` row of its own): those are not the asking module's to
     * restrict or move.
     *
     * @param  list<string>  $mediaIds
     * @return list<string>
     */
    public function claimedByOtherThan(array $mediaIds, string $module): array
    {
        return array_values(MediaUsage::withoutBrandScope()
            ->whereIn('media_item_id', $mediaIds)
            ->where('module', '!=', $module)
            ->distinct()
            ->pluck('media_item_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * Whether an item is a protected upload of this user that no other module
     * has claimed — the shape of a proof a participant has just uploaded and
     * not yet attached (#322). A module that lets a person reference a
     * protected item by id, and then shows it to other people, asks this
     * instead of trusting the id: protected, in this brand, uploaded by the
     * asking user, and with no `MediaUsage` row from a module other than
     * `$module` (a gallery image is claimed by `gallery`, so it never
     * qualifies). One answer for every "no": the caller says nothing about
     * which condition failed.
     */
    public function isUnclaimedUploadBy(string $mediaId, string $brandId, string $userId, string $module): bool
    {
        $protectedUpload = MediaItem::withoutBrandScope()
            ->whereKey($mediaId)
            ->where('brand_id', $brandId)
            ->where('uploaded_by_user_id', $userId)
            ->where('access', MediaAccess::Protected->value)
            ->exists();

        return $protectedUpload
            && ! MediaUsage::withoutBrandScope()
                ->where('media_item_id', $mediaId)
                ->where('module', '!=', $module)
                ->exists();
    }

    /**
     * Deletes every protected upload of a user that no other module has
     * claimed — the leftovers of a person who uploaded a file and never
     * attached it, which an erasure must not leave behind (#322). The same
     * shape `isUnclaimedUploadBy()` answers for one item: protected, uploaded
     * by this user, with no `MediaUsage` row from a module other than
     * `$module`, in any brand. A gallery image (claimed by `gallery`) and a
     * library item are never touched.
     *
     * Platform knows nothing of the asking module's own tables, so the module
     * passes `$isReferenced(mediaId, brandId)` to keep what one of its rows
     * still carries (a proof another person attached is not this user's to
     * erase). Idempotent. Returns how many items were deleted.
     *
     * @param  (Closure(string, string): bool)|null  $isReferenced
     */
    public function deleteUnclaimedUploadsBy(string $userId, string $module, ?Closure $isReferenced = null): int
    {
        $items = MediaItem::withoutBrandScope()
            ->where('uploaded_by_user_id', $userId)
            ->where('access', MediaAccess::Protected->value)
            ->whereNotExists(fn ($usage) => $usage
                ->selectRaw('1')
                ->from((new MediaUsage)->getTable())
                ->whereColumn('media_item_id', (new MediaItem)->getQualifiedKeyName())
                ->where('module', '!=', $module))
            ->get(['id', 'brand_id']);

        $deleted = 0;

        foreach ($items as $item) {
            if ($isReferenced !== null && $isReferenced($item->id, (string) $item->brand_id)) {
                continue;
            }

            $this->delete($item->id);
            $deleted++;
        }

        return $deleted;
    }

    public function respond(string $mediaId, ?string $variant, string $cacheControl, ?string $downloadName = null): StreamedResponse
    {
        $item = MediaItem::withoutBrandScope()->find($mediaId);
        $path = $item === null ? null : ($variant === null ? $item->path : ($item->variants[$variant] ?? null));

        abort_if($item === null || $path === null || ! $this->disks->exists($item->disk), 404);

        $disk = $this->disks->filesystem($item->disk);

        abort_unless($disk->exists($path), 404);

        // A name without an extension gets the stored file's, so a
        // fallback like `image-<id>` still downloads as a usable file.
        if ($downloadName !== null && pathinfo($downloadName, PATHINFO_EXTENSION) === '') {
            $downloadName .= '.'.pathinfo($item->path, PATHINFO_EXTENSION);
        }

        // Inline delivery names nothing of the uploader's: a neutral name
        // with the served file's extension.
        return $disk->response($path, $downloadName ?? 'image.'.pathinfo($path, PATHINFO_EXTENSION), [
            'Content-Type' => $variant === null ? $item->mime_type : 'image/webp',
            'Cache-Control' => $cacheControl,
            'X-Content-Type-Options' => 'nosniff',
        ], $downloadName === null ? 'inline' : 'attachment');
    }

    public function delete(string $mediaId): void
    {
        $item = MediaItem::withoutBrandScope()->find($mediaId);

        if ($item === null) {
            return;
        }

        $this->disks->filesystem($item->disk)->delete([$item->path, ...array_values($item->variants)]);

        DB::transaction(function () use ($item): void {
            MediaUsage::withoutBrandScope()->where('media_item_id', $item->id)->delete();
            $item->delete();
        });
    }

    /**
     * `{brand}/protected/{segment}/{ulid}.{variant}.webp` — the original's
     * name in the variants' own segment.
     */
    private static function variantKey(string $path, string $segment, string $variant): string
    {
        return self::inSegment((string) preg_replace('/(\.[^.\/]+)?$/', '', $path, 1), $segment).'.'.$variant.'.webp';
    }

    private static function inSegment(string $key, string $segment): string
    {
        if (preg_match('#/protected/[^/]+/#', $key) === 1) {
            return (string) preg_replace('#/protected/[^/]+/#', "/protected/{$segment}/", $key, 1);
        }

        // An item stored as library media sits at `{brand}/{file}`: it enters
        // the protected layout here (`protect()`, #322).
        return (string) preg_replace('#^([^/]+)/#', '${1}/protected/'.$segment.'/', $key, 1);
    }

    private static function segmentOf(string $key): ?string
    {
        return preg_match('#/protected/([^/]+)/#', $key, $match) === 1 ? $match[1] : null;
    }

    private static function freshSegment(): string
    {
        return Str::lower(Str::random(40));
    }
}
