<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Admission\Actions\SaveEventDoorChecks;
use Konventix\Admission\Data\AdmissionDoorChecksData;
use Konventix\Admission\Data\DoorChecksData;
use Konventix\Admission\Data\EventDoorCheckData;
use Konventix\Admission\Http\Controllers\Api\Concerns\ResolvesAdmissionRows;
use Konventix\Admission\Lookups\EntranceLookups;
use Konventix\Admission\Queries\EntranceSetupEventQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;

/**
 * An event's door checks through the token API (#684): the console's Door
 * checks tab (`Admin\DoorCheckController`) over the same Query and Action,
 * under `admission.manage-checkpoints`. The list is saved whole; devices pick
 * it up with their next delta, as after a console save.
 */
final class DoorCheckApiController
{
    use ResolvesAdmissionRows;

    #[Endpoint(summary: 'The event-wide door checks every guest is asked about, in order, with the limits they are saved under')]
    #[Returns(data: AdmissionDoorChecksData::class)]
    public function show(Request $request, string $event, ActionDispatcher $dispatcher, EntranceLookups $lookups): JsonResponse
    {
        $summary = $this->event($request, $dispatcher, EntranceSetupEventQuery::class, $event);

        return response()->json(['data' => (new AdmissionDoorChecksData(EventDoorCheckData::ofProfile($lookups->profile($summary))))->toArray()]);
    }

    #[Endpoint(summary: 'Replace the whole list of door checks', errors: ['validation_failed'], request: DoorChecksData::class)]
    #[Returns(data: AdmissionDoorChecksData::class)]
    public function update(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $summary = $this->event($request, $dispatcher, EntranceSetupEventQuery::class, $event);
        $data = DoorChecksData::validateAndCreate($request->all());

        /** @var list<EventDoorCheckData> $saved */
        $saved = $dispatcher->dispatch(SaveEventDoorChecks::class, $summary, $data->checks);

        return response()->json(['data' => (new AdmissionDoorChecksData($saved))->toArray()]);
    }
}
