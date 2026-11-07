<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Gallery\Actions\CreateGallery;
use Konventix\Gallery\Actions\DeleteGallery;
use Konventix\Gallery\Actions\PublishGallery;
use Konventix\Gallery\Actions\UnpublishGallery;
use Konventix\Gallery\Actions\UpdateGallery;
use Konventix\Gallery\Data\GalleryApiData;
use Konventix\Gallery\Data\GalleryInput;
use Konventix\Gallery\Enums\GalleryState;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Exceptions\GalleryRefused;
use Konventix\Gallery\Http\Controllers\Api\Concerns\ResolvesGalleryRows;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Queries\GalleriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Models\Scopes\BrandScope;

/**
 * A brand's galleries through the token API (#685): the console's list and
 * form (`Admin\GalleryAdminController`) over the same Query and Actions, all
 * under `gallery.manage-galleries`. A controller here only dispatches. The
 * Query is the capability, so the draft and members-only galleries are the
 * manager's alone; nobody reads a gallery here as a visitor would.
 *
 * Publishing and a visibility change move the files to new keys in a queued
 * job after commit (D-GAL-06); `moving` says it is not done yet.
 */
final class GalleryApiController
{
    use ResolvesGalleryRows;

    #[Endpoint(summary: 'List the galleries of a brand by name', query: ['state' => 'string', 'visibility' => 'string', 'event' => 'string', 'limit' => 'int'])]
    #[Returns(list: true, data: GalleryApiData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $state = GalleryState::tryFrom((string) $request->query('state'));
        $visibility = GalleryVisibility::tryFrom((string) $request->query('visibility'));
        $event = $request->query('event');

        $page = $dispatcher->query(GalleriesQuery::class, [$this->brandId($request)])
            ->withCount(['images' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)])
            ->when($state !== null, fn ($query) => $query->where('state', $state?->value))
            ->when($visibility !== null, fn ($query) => $query->where('visibility', $visibility?->value))
            ->when(is_string($event) && $event !== '', fn ($query) => $query->where('event_id', $event))
            ->orderBy('name')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 100)));

        return ListEnvelope::from($page, fn (Gallery $gallery): array => GalleryApiData::ofModel($gallery, (int) $gallery->getAttribute('images_count'))->toArray());
    }

    #[Endpoint(summary: 'Show a gallery')]
    #[Returns(data: GalleryApiData::class)]
    public function show(Request $request, string $gallery, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->answer($this->gallery($dispatcher, $this->brandId($request), $gallery));
    }

    #[Endpoint(summary: 'Create a gallery of a brand as a draft', errors: ['validation_failed'], request: GalleryInput::class)]
    #[Returns(data: GalleryApiData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brandId = $this->brandId($request);
        $input = GalleryInput::validateAndCreate($request->all());

        try {
            /** @var Gallery $gallery */
            $gallery = $dispatcher->dispatch(CreateGallery::class, $brandId, $input);
        } catch (GalleryRefused $refused) {
            throw $refused->toValidationException();
        }

        return $this->answer($gallery, 201);
    }

    #[Endpoint(summary: 'Replace a gallery\'s name, address, description, event, cover, visibility and comment mode', errors: ['validation_failed'], request: GalleryInput::class)]
    #[Returns(data: GalleryApiData::class)]
    public function update(Request $request, string $gallery, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->gallery($dispatcher, $this->brandId($request), $gallery);
        $input = GalleryInput::validateAndCreate($request->all());

        try {
            $model = $dispatcher->dispatch(UpdateGallery::class, $model, $input);
        } catch (GalleryRefused $refused) {
            throw $refused->toValidationException();
        }

        return $this->answer($model);
    }

    #[Endpoint(summary: 'Delete a gallery with all its images, their files, comments and reactions', noContent: true)]
    public function destroy(Request $request, string $gallery, ActionDispatcher $dispatcher): Response
    {
        $dispatcher->dispatch(DeleteGallery::class, $this->gallery($dispatcher, $this->brandId($request), $gallery));

        return response()->noContent();
    }

    #[Endpoint(summary: 'Publish a gallery that has at least one processed image', errors: ['validation_failed'])]
    #[Returns(data: GalleryApiData::class)]
    public function publish(Request $request, string $gallery, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->gallery($dispatcher, $this->brandId($request), $gallery);

        try {
            $model = $dispatcher->dispatch(PublishGallery::class, $model);
        } catch (GalleryRefused $refused) {
            throw $refused->toValidationException();
        }

        return $this->answer($model);
    }

    #[Endpoint(summary: 'Take a gallery back to draft')]
    #[Returns(data: GalleryApiData::class)]
    public function unpublish(Request $request, string $gallery, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $dispatcher->dispatch(UnpublishGallery::class, $this->gallery($dispatcher, $this->brandId($request), $gallery));

        return $this->answer($model);
    }

    private function answer(Gallery $gallery, int $status = 200): JsonResponse
    {
        $count = $gallery->images()->withoutGlobalScope(BrandScope::class)->count();

        return response()->json(['data' => GalleryApiData::ofModel($gallery, $count)->toArray()], $status);
    }
}
