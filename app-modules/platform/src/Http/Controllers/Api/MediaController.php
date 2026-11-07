<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Platform\Actions\DeleteMediaItem;
use Konventix\Platform\Actions\UploadMediaItem;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\MediaListItemData;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Media\MediaUploadRules;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Queries\MediaItemsQuery;

/**
 * A brand's media library through the token API. `index` (#664) is the
 * console's library list (`Admin\MediaAdminController::index`) through the
 * same `MediaItemsQuery` (`platform.view-media`, narrowed to the console
 * scope, library files only), pinned to the brand of the path, so a client can
 * choose a file by id for a module that stores one (a sponsor's logo).
 *
 * `store` (#736, D-V1-03 amended) is the console's upload: the same rules
 * (`Media\MediaUploadRules`) and the same `UploadMediaItem` Action
 * (`platform.manage-media`, brand reach, audit). The answer carries the id to
 * set on a sponsor. There is no fetch from a URL, and no MCP tool: an upload
 * is a binary part, which a tool call does not carry (operator's decision).
 */
final class MediaController
{
    #[Endpoint(summary: 'List the files of a brand\'s media library, newest first, to choose one by id', errors: ['validation_failed'], query: ['type' => 'string', 'search' => 'string'])]
    #[Returns(list: true, data: MediaListItemData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher, MediaLibrary $library): JsonResponse
    {
        $filters = $request->validate([
            'type' => ['nullable', 'in:image'],
            'search' => ['nullable', 'string', 'max:80'],
        ]);

        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        // Each picture is measured from its stored file, so a page is small by default.
        $page = $dispatcher->query(MediaItemsQuery::class, [(string) $brand->getKey()], isset($filters['search']) ? trim($filters['search']) : null)
            ->when(($filters['type'] ?? null) === 'image', fn ($query) => $query->where('mime_type', 'like', 'image/%'))
            ->orderByDesc('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 25), 50)));

        return ListEnvelope::from($page, fn (MediaItem $item): array => MediaListItemData::fromModel($item, $library)->toArray());
    }

    #[Endpoint(summary: 'Delete a file of a brand\'s media library; refused with 422 while anything still uses it', errors: ['validation_failed', 'not_found'], noContent: true)]
    public function destroy(Request $request, string $media, ActionDispatcher $dispatcher): Response
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        $item = $dispatcher->query(MediaItemsQuery::class, [(string) $brand->getKey()])->whereKey($media)->firstOrFail();

        $dispatcher->dispatch(DeleteMediaItem::class, $item);

        return response()->noContent();
    }

    #[Endpoint(summary: 'Upload a file (jpg, png, gif, webp or pdf, up to 10 MB; no SVG) to a brand\'s media library and get its id', errors: ['validation_failed'], multipart: ['file' => 'file!', 'altText' => '?string'])]
    #[Returns(data: MediaListItemData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher, MediaLibrary $library): JsonResponse
    {
        $validated = $request->validate([
            'file' => MediaUploadRules::file(),
            'altText' => MediaUploadRules::altText(),
        ]);

        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        // Validation runs before the capability, as in the console (addendum §7 #3).
        // No uploader id: the audit entry names the token, and a token is no user row.
        $item = $dispatcher->dispatch(UploadMediaItem::class, (string) $brand->getKey(), $validated['file'], $validated['altText'] ?? null, null);

        return response()->json(['data' => MediaListItemData::fromModel($item, $library)->toArray()], 201);
    }
}
