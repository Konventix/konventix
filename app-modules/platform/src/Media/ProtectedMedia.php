<?php

declare(strict_types=1);

namespace Konventix\Platform\Media;

use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
            default => 'bin',
        };
        $path = self::keyFor($brandId, $extension);

        $this->disks->filesystem($disk)->putFileAs(dirname($path), $file, basename($path));

        $item = new MediaItem([
            'disk' => $disk,
            'path' => $path,
            'original_filename' => $file->getClientOriginalName(),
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

        $variants = [];

        foreach ($rendered as $name => $bytes) {
            $variants[$name] = self::variantKey($item->path, $name);
            $disk->put($variants[$name], $bytes);
        }

        $item->forceFill(['variants' => $variants, 'variants_generated_at' => now()])->save();

        return true;
    }

    /**
     * @param  list<string>  $mediaIds
     */
    public function restrict(array $mediaIds): void
    {
        MediaItem::withoutBrandScope()->whereKey($mediaIds)->update(['access' => MediaAccess::Protected->value]);
    }

    /**
     * @param  list<string>  $mediaIds
     */
    public function release(array $mediaIds): void
    {
        MediaItem::withoutBrandScope()->whereKey($mediaIds)->update(['access' => MediaAccess::Public->value]);
    }

    /**
     * Copy everything to a fresh segment, point the row there, then delete
     * the old keys — a crash in between leaves the item readable at its new
     * keys and a stray old copy, never a row pointing at nothing.
     */
    public function rekey(string $mediaId): void
    {
        $item = MediaItem::withoutBrandScope()->find($mediaId);

        if ($item === null) {
            return;
        }

        $disk = $this->disks->filesystem($item->disk);
        $segment = Str::lower(Str::random(40));
        $move = static fn (string $key): string => (string) preg_replace('#/protected/[^/]+/#', "/protected/{$segment}/", $key, 1);
        $old = [$item->path, ...array_values($item->variants)];
        $variants = array_map($move, $item->variants);

        foreach ($old as $key) {
            if ($disk->exists($key)) {
                $disk->copy($key, $move($key));
            }
        }

        $item->forceFill(['path' => $move($item->path), 'variants' => $variants])->save();
        $disk->delete($old);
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

        return $disk->response($path, $downloadName ?? $item->original_filename, [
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

    private static function variantKey(string $path, string $variant): string
    {
        return preg_replace('/(\.[^.\/]+)?$/', '', $path, 1).'.'.$variant.'.webp';
    }
}
