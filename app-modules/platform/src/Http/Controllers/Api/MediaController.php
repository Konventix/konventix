<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\MediaListItemData;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Queries\MediaItemsQuery;

/**
 * A brand's media library, read only (#664): the console's library list
 * (`Admin\MediaAdminController::index`) through the same `MediaItemsQuery`
 * (`platform.view-media`, narrowed to the console scope, library files only),
 * pinned to the brand of the path. It exists so a client can choose a file by
 * id for a module that stores one (a sponsor's logo; the gallery later). There
 * is no upload and no fetch from a URL: files come into the library through
 * the console.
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
}
