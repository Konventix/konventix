<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Gallery\Actions\MoveGalleryImages;
use Konventix\Gallery\Actions\RemoveGalleryImages;
use Konventix\Gallery\Actions\ReorderGalleryImages;
use Konventix\Gallery\Actions\UpdateGalleryImage;
use Konventix\Gallery\Data\GalleryApiImageData;
use Konventix\Gallery\Data\GalleryImageCaptionInput;
use Konventix\Gallery\Data\GalleryImageIdsInput;
use Konventix\Gallery\Data\GalleryImageMoveInput;
use Konventix\Gallery\Data\GalleryImagesAffectedData;
use Konventix\Gallery\Exceptions\GalleryRefused;
use Konventix\Gallery\Http\Controllers\Api\Concerns\ResolvesGalleryRows;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Gallery\Queries\GalleryImagesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;

/**
 * The images of one gallery through the token API (#685): the console's image
 * endpoints (`Admin\GalleryImageAdminController`) over the same Queries and
 * Actions, metadata only. There is no upload here: gallery images allow 30 MB
 * with their own format rules, which the API ingress does not carry.
 *
 * Removing images deletes their files for good once the queued slices have
 * run (`DeleteGalleryMedia`); a dry run rolls the rows back before anything
 * is queued, so it deletes nothing.
 */
final class GalleryImageApiController
{
    use ResolvesGalleryRows;

    #[Endpoint(summary: 'List a gallery\'s images in grid order, every processing state', query: ['limit' => 'int'])]
    #[Returns(list: true, data: GalleryApiImageData::class)]
    public function index(Request $request, string $gallery, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->gallery($dispatcher, $this->brandId($request), $gallery);

        $page = $dispatcher->query(GalleryImagesQuery::class, [$model->brand_id])
            ->where('gallery_id', $model->id)
            ->orderBy('sort_key')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 100), 200)));

        return ListEnvelope::from($page, fn (GalleryImage $image): array => GalleryApiImageData::ofModel($image)->toArray());
    }

    #[Endpoint(summary: 'Replace an image\'s caption and alt text; null clears one', errors: ['validation_failed'], request: GalleryImageCaptionInput::class)]
    #[Returns(data: GalleryApiImageData::class)]
    public function update(Request $request, string $gallery, string $image, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->image($dispatcher, $this->gallery($dispatcher, $this->brandId($request), $gallery), $image);
        $input = GalleryImageCaptionInput::validateAndCreate($request->all());

        /** @var GalleryImage $updated */
        $updated = $dispatcher->dispatch(UpdateGalleryImage::class, $model, $input->caption, $input->altText);

        return response()->json(['data' => GalleryApiImageData::ofModel($updated)->toArray()]);
    }

    #[Endpoint(summary: 'Put the named images first in the order sent; images not named follow by capture time', errors: ['validation_failed'], request: GalleryImageIdsInput::class)]
    #[Returns(data: GalleryImagesAffectedData::class)]
    public function reorder(Request $request, string $gallery, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->gallery($dispatcher, $this->brandId($request), $gallery);
        $input = GalleryImageIdsInput::validateAndCreate($request->all());

        try {
            $dispatcher->dispatch(ReorderGalleryImages::class, $model, $input->imageIds);
        } catch (GalleryRefused $refused) {
            throw $refused->toValidationException('imageIds');
        }

        return response()->json(['data' => (new GalleryImagesAffectedData(count($input->imageIds)))->toArray()]);
    }

    #[Endpoint(summary: 'Move images to another gallery of the same brand', errors: ['validation_failed'], request: GalleryImageMoveInput::class)]
    #[Returns(data: GalleryImagesAffectedData::class)]
    public function move(Request $request, string $gallery, ActionDispatcher $dispatcher): JsonResponse
    {
        $brandId = $this->brandId($request);
        $from = $this->gallery($dispatcher, $brandId, $gallery);
        $input = GalleryImageMoveInput::validateAndCreate($request->all());
        $to = $this->gallery($dispatcher, $brandId, $input->targetGalleryId);

        try {
            $moved = (int) $dispatcher->dispatch(MoveGalleryImages::class, $from, $to, $input->imageIds);
        } catch (GalleryRefused $refused) {
            throw $refused->toValidationException('targetGalleryId');
        }

        return response()->json(['data' => (new GalleryImagesAffectedData($moved))->toArray()]);
    }

    #[Endpoint(summary: 'Remove images of a gallery for good, with their files, comments and reactions', errors: ['validation_failed'], request: GalleryImageIdsInput::class)]
    #[Returns(data: GalleryImagesAffectedData::class)]
    public function remove(Request $request, string $gallery, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->gallery($dispatcher, $this->brandId($request), $gallery);
        $input = GalleryImageIdsInput::validateAndCreate($request->all());

        return response()->json(['data' => (new GalleryImagesAffectedData((int) $dispatcher->dispatch(RemoveGalleryImages::class, $model, $input->imageIds)))->toArray()]);
    }
}
