<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Sponsoring\Actions\CreateSponsor;
use Konventix\Sponsoring\Actions\DeleteSponsor;
use Konventix\Sponsoring\Actions\UpdateSponsor;
use Konventix\Sponsoring\Data\SponsorData;
use Konventix\Sponsoring\Data\SponsorInput;
use Konventix\Sponsoring\Exceptions\SponsorInUse;
use Konventix\Sponsoring\Http\Controllers\Api\Concerns\ResolvesSponsoringRows;
use Konventix\Sponsoring\Models\Sponsor;
use Konventix\Sponsoring\Queries\SponsorsQuery;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A brand's sponsors through the token API (#664): the console's sponsor
 * list and form (`Admin\SponsorAdminController`) over the same Query and
 * Actions, all under `sponsoring.manage-sponsors`. A controller here only
 * dispatches. The logo rules (this brand's library, landscape) are
 * `GuardsSponsorLogos`', so a bad choice is a 422 on `logoMediaId` or
 * `logoDarkMediaId` exactly as in the console.
 */
final class SponsorApiController
{
    use ResolvesSponsoringRows;

    #[Endpoint(summary: 'List the sponsors of a brand by name')]
    #[Returns(list: true, data: SponsorData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher, MediaLibrary $library): JsonResponse
    {
        $page = $dispatcher->query(SponsorsQuery::class, [$this->brandId($request)])
            ->orderBy('name')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (Sponsor $sponsor): array => SponsorData::ofModel($sponsor, $library)->toArray());
    }

    #[Endpoint(summary: 'Create a sponsor of a brand', errors: ['validation_failed'], request: SponsorInput::class)]
    #[Returns(data: SponsorData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher, MediaLibrary $library): JsonResponse
    {
        $brandId = $this->brandId($request);
        $input = SponsorInput::validateAndCreate($request->all());

        /** @var Sponsor $sponsor */
        $sponsor = $dispatcher->dispatch(CreateSponsor::class, $brandId, $input);

        return response()->json(['data' => SponsorData::ofModel($sponsor, $library)->toArray()], 201);
    }

    #[Endpoint(summary: 'Replace a sponsor\'s name, link, logos, description and active flag', errors: ['validation_failed'], request: SponsorInput::class)]
    #[Returns(data: SponsorData::class)]
    public function update(Request $request, string $sponsor, ActionDispatcher $dispatcher, MediaLibrary $library): JsonResponse
    {
        $model = $this->rows($dispatcher)->sponsor([$this->brandId($request)], $sponsor);
        $input = SponsorInput::validateAndCreate($request->all());

        $model = $dispatcher->dispatch(UpdateSponsor::class, $model, $input);

        return response()->json(['data' => SponsorData::ofModel($model, $library)->toArray()]);
    }

    #[Endpoint(summary: 'Delete a sponsor that nothing uses', errors: ['in_use'], noContent: true)]
    public function destroy(Request $request, string $sponsor, ActionDispatcher $dispatcher): Response
    {
        $model = $this->rows($dispatcher)->sponsor([$this->brandId($request)], $sponsor);

        try {
            $dispatcher->dispatch(DeleteSponsor::class, $model);
        } catch (SponsorInUse) {
            // Chosen for an event or a competition, named by a prize or shown in a page block (D-SPO-05).
            throw new ConflictHttpException('in_use');
        }

        return response()->noContent();
    }
}
