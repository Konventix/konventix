<?php

declare(strict_types=1);

namespace Konventix\Platform\Media;

use Illuminate\Contracts\Filesystem\Filesystem;
use Konventix\Platform\Caching\RequestMemo;
use Konventix\Platform\Data\MediaItemData;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\MediaUsage;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Storage\DiskResolver;

/**
 * The sanctioned read/reference API of the media library (ADR-0035):
 * consumers hold a media ULID and call this service — "Platform's own read
 * API is the only sanctioned way to turn a media ULID into something
 * renderable." No consumer ever sees a disk or path.
 *
 * Lookups run `withoutBrandScope` deliberately: a consumer passes the ULID
 * it stored, and that ULID already implies the brand — resolution must not
 * depend on which brand (or operator host) is ambient when rendering
 * happens (queued mail, admin previews).
 *
 * Disk resolution goes through {@see DiskResolver}, which is request-scoped
 * because a brand may bring its own bucket (ADR-0043 point 6) — so an
 * instance of this class must be resolved per request too, never captured at
 * boot.
 */
class MediaLibrary
{
    public function __construct(private readonly DiskResolver $disks) {}

    /**
     * Resolve a media ULID to a public URL, optionally for a named variant.
     * Unknown ULIDs and unknown variants resolve to null — a stale
     * reference renders as a missing image, not an exception (mirrors the
     * block renderer's graceful-degradation stance).
     *
     * `$absolute` is true for anything that leaves the site (mails, API,
     * calendar files, PDFs, OG tags). A payload that a cache stores for the
     * browser passes false: the app-served route then comes back
     * root-relative, so the entry does not pin the host of whichever request
     * filled it (0.24.2). A `public_direct` disk's own URL is the same on
     * every host either way.
     */
    public function urlFor(string $mediaId, ?string $variant = null, bool $absolute = true): ?string
    {
        return $this->referenceFor($mediaId, $variant, $absolute)['url'] ?? null;
    }

    /**
     * Resolve a media ULID to everything a renderer needs to display it: the
     * URL plus the item's own alt text.
     *
     * One method rather than `urlFor()` + an `altText()` companion because a
     * consumer that renders an image needs both, and two calls would mean two
     * lookups of the same row for every image on a page.
     *
     * Same graceful degradation as everything else here: an unknown ULID or
     * unknown variant resolves to null.
     *
     * @return array{url: string, altText: string|null}|null
     */
    public function referenceFor(string $mediaId, ?string $variant = null, bool $absolute = true): ?array
    {
        $item = $this->item($mediaId);

        if ($item === null || $item->access === MediaAccess::Protected) {
            return null;
        }

        $path = $this->pathFor($item, $variant);

        if ($path === null) {
            return null;
        }

        return [
            'url' => $this->deliveryUrl($item, $path, $variant, $absolute),
            'altText' => $item->alt_text,
        ];
    }

    /**
     * The `srcset` attribute value for a media ULID: the URLs of its
     * width-bound variants (`ThumbnailGenerator::SRCSET_WIDTHS`) with their
     * widths, narrowest first — `"/media/x/thumb 480w, /media/x/w640 640w"`.
     * Null when there is nothing to choose from: unknown ULID, protected or
     * gallery media (the same answer `referenceFor()` gives — a gallery
     * original is never linked), or an item that carries none of the
     * variants (a picture narrower than 480px, an SVG, a row uploaded before
     * the set existed and not yet backfilled). The caller then renders the
     * plain `url` from `referenceFor()`, which is the original and so the
     * fallback.
     *
     * The URLs come from the same `deliveryUrl()` as `urlFor()`, so a
     * `public_direct` disk hands out its own bucket URL for every candidate.
     * The original is deliberately not a candidate: its width is not stored
     * and a `w` descriptor needs one; the largest variant covers any slot up
     * to 1920 CSS pixels.
     *
     * @see ThumbnailGenerator
     */
    public function srcsetFor(string $mediaId, bool $absolute = true): ?string
    {
        $item = $this->item($mediaId);

        if ($item === null || $item->access !== MediaAccess::Library) {
            return null;
        }

        $candidates = [];

        foreach (ThumbnailGenerator::SRCSET_WIDTHS as $variant => $width) {
            $path = $item->variants[$variant] ?? null;

            if ($path !== null) {
                $candidates[] = sprintf('%s %dw', $this->deliveryUrl($item, $path, $variant, $absolute), $width);
            }
        }

        return $candidates === [] ? null : implode(', ', $candidates);
    }

    /**
     * `referenceFor()` for many items: one query for the ids this request has
     * not read yet. For a page that loops over pictures (venues, galleries).
     *
     * @param  list<string>  $mediaIds
     * @return array<string, array{url: string, altText: string|null}|null>
     */
    public function referencesFor(array $mediaIds, ?string $variant = null, bool $absolute = true): array
    {
        $this->preload($mediaIds);
        $references = [];

        foreach ($mediaIds as $id) {
            $references[$id] = $this->referenceFor($id, $variant, $absolute);
        }

        return $references;
    }

    /**
     * Reads the given items in one query and remembers them for the rest of
     * the request. Unknown ids are remembered as unknown.
     *
     * @param  list<string>  $mediaIds
     */
    public function preload(array $mediaIds): void
    {
        $memo = app(RequestMemo::class);
        $missing = array_values(array_filter(
            array_unique($mediaIds),
            static fn (string $id): bool => ! $memo->has(self::memoKey($id)),
        ));

        if ($missing === []) {
            return;
        }

        $items = MediaItem::withoutBrandScope()->whereKey($missing)->get()->keyBy('id');

        foreach ($missing as $id) {
            $item = $items->get($id) ?? false;
            $memo->remember(self::memoKey($id), static fn (): MediaItem|false => $item);
        }
    }

    /**
     * One find per item per request (0.24.2). `MediaItem` forgets its entry
     * on save and delete, so a change made in this request is seen.
     */
    private function item(string $mediaId): ?MediaItem
    {
        $item = app(RequestMemo::class)->remember(
            self::memoKey($mediaId),
            static fn (): MediaItem|false => MediaItem::withoutBrandScope()->find($mediaId) ?? false,
        );

        return $item === false ? null : $item;
    }

    public static function memoKey(string $mediaId): string
    {
        return "media-item:{$mediaId}";
    }

    /**
     * `urlFor()` for many items in one query. Ids that are unknown, protected
     * (or, with `$only`, of another access) or lack the variant map to null.
     *
     * @param  list<string>  $mediaIds
     * @return array<string, string|null>
     */
    public function urlsFor(array $mediaIds, ?string $variant = null, ?MediaAccess $only = null, bool $absolute = true): array
    {
        if ($mediaIds === []) {
            return [];
        }

        $this->preload($mediaIds);
        $urls = [];

        foreach ($mediaIds as $id) {
            $item = $this->item($id);
            $path = $item === null || $item->access === MediaAccess::Protected || ($only !== null && $item->access !== $only) ? null : $this->pathFor($item, $variant);
            $urls[$id] = $path === null ? null : $this->deliveryUrl($item, $path, $variant, $absolute);
        }

        return $urls;
    }

    /**
     * Whether a media item belongs to the given brand — the ownership check
     * a module other than Platform needs before it lets a form reference a
     * media ULID (ADR-0035). A direct `MediaItem` query from outside this
     * module would cross the boundary ArchitectureTest enforces (ADR-0004);
     * this is the sanctioned doorway instead.
     */
    public function belongsToBrand(string $mediaId, string $brandId): bool
    {
        return MediaItem::withoutBrandScope()->whereKey($mediaId)->where('brand_id', $brandId)->exists();
    }

    /**
     * The stored bytes of a library PDF of the given brand, or null when the
     * item is unknown, belongs to another brand, is not a PDF or is gone from
     * its disk. For a module that composes a document from an uploaded PDF
     * (Admission's A6 badge, #759) and may not read `MediaItem` itself.
     */
    public function pdfContentsOf(string $mediaId, string $brandId): ?string
    {
        $item = MediaItem::withoutBrandScope()
            ->whereKey($mediaId)
            ->where('brand_id', $brandId)
            ->where('access', MediaAccess::Library->value)
            ->where('mime_type', 'application/pdf')
            ->first();

        if ($item === null) {
            return null;
        }

        $disk = $this->disks->filesystem($item->disk);

        return $disk->exists($item->path) ? $disk->get($item->path) : null;
    }

    /**
     * Whether a media item is an image of the given brand's library — what a
     * picker offers (`pickableImages()`), as a yes/no for a save that takes a
     * picture. Public and protected gallery images (proofs among them) and
     * non-images are not library pictures.
     */
    public function isLibraryImageOf(string $mediaId, string $brandId): bool
    {
        return MediaItem::withoutBrandScope()
            ->whereKey($mediaId)
            ->where('brand_id', $brandId)
            ->where('access', MediaAccess::Library->value)
            ->where('mime_type', 'like', 'image/%')
            ->exists();
    }

    /**
     * A brand's images, most recent first, ready for a picker like
     * `MediaPicker.vue` (ADR-0035). The same doorway `belongsToBrand()` is:
     * a module other than Platform may not query `MediaItem` itself, so this
     * is how its admin controller gets the candidate list
     * `StaticPageAdminController::edit()` builds inline for its own module.
     *
     * @return list<MediaItemData>
     */
    public function pickableImages(string $brandId, int $limit = 200): array
    {
        return array_values(MediaItem::withoutBrandScope()
            ->withCount(['usages' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)])
            ->where('brand_id', $brandId)
            ->where('access', MediaAccess::Library->value)
            ->where('mime_type', 'like', 'image/%')
            ->latest()
            ->limit($limit)
            ->get()
            ->map(fn (MediaItem $item): MediaItemData => MediaItemData::fromModel($item, $this))
            ->all());
    }

    /**
     * The stored original's size in pixels, for a consumer that has a rule
     * about shape — Sponsoring's landscape logo is the first (event sponsors
     * design D-SPO-02). Measured from the bytes on the item's own disk,
     * because the library keeps no dimension columns; the doorway is here so
     * no consumer ever touches a disk (ADR-0035).
     *
     * Same graceful degradation as everything else here: an unknown ULID, a
     * file missing on disk or bytes PHP cannot measure resolve to null.
     *
     * @return array{width: int, height: int}|null
     */
    public function dimensionsOf(string $mediaId): ?array
    {
        $item = MediaItem::withoutBrandScope()->find($mediaId);

        if ($item === null) {
            return null;
        }

        $disk = $this->disks->filesystem($item->disk);

        if (! $disk->exists($item->path)) {
            return null;
        }

        // `@`: getimagesizefromstring() raises a notice on bytes that are no
        // image before it answers false, and false is the answer we want.
        // The size sits in the first bytes of every format we store, so a
        // list of many pictures (the token API's media list, #664) reads a
        // head, not up to 10 MB each from a remote disk; a file whose size is
        // not in its head (a JPEG with a large preview first) is read whole.
        $size = false;
        $head = $disk->readStream($item->path);

        if (is_resource($head)) {
            $size = @getimagesizefromstring((string) stream_get_contents($head, 262144));
            fclose($head);
        }

        if ($size === false) {
            $size = @getimagesizefromstring((string) $disk->get($item->path));
        }

        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            return null;
        }

        return ['width' => $size[0], 'height' => $size[1]];
    }

    /**
     * Where a reader fetches this object from (ADR-0043).
     *
     * A disk marked `public_direct` is readable without the application —
     * the local disk through the `public/storage` symlink, an object store
     * through a public bucket or CDN — so its own URL is handed out and the
     * bytes never touch a worker. Anything else is served through the
     * application's media route.
     *
     * The flag is deployment configuration and is never inferred from the
     * driver: a bucket's readability is a property of how the operator
     * created it, and guessing wrong yields either broken images or needless
     * proxying. `storage:doctor` is what checks the claim.
     *
     * Resolution stays network-free either way — this builds a URL, it never
     * asks the store whether the object is there.
     */
    private function deliveryUrl(MediaItem $item, string $path, ?string $variant, bool $absolute = true): string
    {
        if ($this->disks->isPublicDirect($item->disk)) {
            return $this->disks->filesystem($item->disk)->url($path);
        }

        return route('platform.media.show', array_filter([
            'media' => $item->getKey(),
            'variant' => $variant,
        ]), $absolute);
    }

    /**
     * Resolve a media ULID to a `data:` URI containing the asset's bytes, for
     * renderers that cannot fetch a URL.
     *
     * This exists because server-side PDF rendering cannot use `urlFor()`:
     * dompdf ships with remote fetching disabled, so an `http://` image
     * silently renders as nothing. Enabling remote fetching instead would let
     * any stored media reference trigger an outbound request from the server
     * at render time, which is a much worse trade than inlining bytes.
     *
     * It is a method *here* rather than a `Storage::disk(...)->path()` call in
     * the consuming module because this class is the media library's only
     * sanctioned doorway (ADR-0035) — "no consumer ever sees a disk or path".
     * Widening that doorway keeps the rule intact; reaching around it would
     * not.
     *
     * Same graceful degradation as `urlFor()`: an unknown ULID, unknown
     * variant, or missing file resolves to null so a stale reference renders
     * as a missing image rather than failing the document.
     */
    public function dataUriFor(string $mediaId, ?string $variant = null): ?string
    {
        $item = MediaItem::withoutBrandScope()->find($mediaId);

        // Gallery media's original carries EXIF incl. GPS (ADR-0077).
        if ($item === null || $item->access !== MediaAccess::Library) {
            return null;
        }

        $path = $this->pathFor($item, $variant);

        if ($path === null) {
            return null;
        }

        $disk = $this->disks->filesystem($item->disk);

        if (! $disk->exists($path)) {
            return null;
        }

        return $this->dataUri($disk, $path);
    }

    /**
     * `dataUriFor()` with a preference list: the bytes of the first named
     * variant the item actually carries on disk, the original when it has
     * none of them. One row lookup however long the list, and the same
     * graceful degradation — unknown ULID, nothing on disk — as everywhere
     * else here.
     *
     * For a PDF renderer inlining a picture (the ticket's banner and brand
     * logo): a generated variant is a fraction of the original's bytes, but
     * a row uploaded before that variant existed carries no such key and
     * must still render, so the caller names what it would like and takes
     * what there is. The original is the last resort, never skipped — a
     * missing picture, not a larger one, is the failure this avoids.
     *
     * @param  list<string>  $variants  most preferred first
     */
    public function dataUriForPreferring(string $mediaId, array $variants): ?string
    {
        $item = MediaItem::withoutBrandScope()->find($mediaId);

        if ($item === null || $item->access !== MediaAccess::Library) {
            return null;
        }

        $disk = $this->disks->filesystem($item->disk);

        foreach ([...$variants, null] as $variant) {
            $path = $this->pathFor($item, $variant);

            if ($path !== null && $disk->exists($path)) {
                return $this->dataUri($disk, $path);
            }
        }

        return null;
    }

    private function dataUri(Filesystem $disk, string $path): string
    {
        return sprintf(
            'data:%s;base64,%s',
            $disk->mimeType($path) ?: 'application/octet-stream',
            base64_encode($disk->get($path) ?? ''),
        );
    }

    /**
     * The stored path behind an item's variant, or the original when no
     * variant is asked for. Null means the item has no such variant — or it
     * is gallery media, whose original (EXIF and GPS included) is never
     * linked (ADR-0077, D-GAL-05).
     */
    private function pathFor(MediaItem $item, ?string $variant): ?string
    {
        if ($variant === null) {
            return $item->access === MediaAccess::Library ? $item->path : null;
        }

        return $item->variants[$variant] ?? null;
    }

    /**
     * Record that a module's entity references a media item. Idempotent —
     * re-recording the same reference is a no-op.
     */
    public function recordUsage(string $mediaId, string $module, string $entityType, string $entityId): void
    {
        $item = MediaItem::withoutBrandScope()->findOrFail($mediaId);

        $exists = MediaUsage::withoutBrandScope()
            ->where('media_item_id', $item->id)
            ->where('module', $module)
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->exists();

        if ($exists) {
            return;
        }

        $usage = new MediaUsage([
            'media_item_id' => $item->id,
            'module' => $module,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
        ]);
        // The usage lives in the item's brand, not the ambient context.
        $usage->brand_id = $item->brand_id;
        $usage->save();
    }

    /**
     * Release a previously recorded reference. Unknown references are a
     * no-op — release must be safe to call from delete paths that cannot
     * know whether the reference was ever recorded.
     */
    public function releaseUsage(string $mediaId, string $module, string $entityType, string $entityId): void
    {
        MediaUsage::withoutBrandScope()
            ->where('media_item_id', $mediaId)
            ->where('module', $module)
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->delete();
    }
}
