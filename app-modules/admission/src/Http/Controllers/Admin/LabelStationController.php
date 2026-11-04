<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Admission\Actions\CreateLabelStation;
use Konventix\Admission\Actions\PlaceLabelStation;
use Konventix\Admission\Actions\RequestTestLabel;
use Konventix\Admission\Actions\RevokeLabelStation;
use Konventix\Admission\Actions\SetLabelStationPrintOnCheckIn;
use Konventix\Admission\Data\CheckpointOptionData;
use Konventix\Admission\Data\CreateLabelStationData;
use Konventix\Admission\Data\EntranceTabsData;
use Konventix\Admission\Data\IssuedLabelStationData;
use Konventix\Admission\Data\LabelStationRowData;
use Konventix\Admission\Data\LaneOptionData;
use Konventix\Admission\Data\PlaceLabelStationData;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesConsoleRows;
use Konventix\Admission\Lookups\EntranceLookups;
use Konventix\Admission\Lookups\LabelStationLookups;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\CheckpointLane;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Models\LabelStation;
use Konventix\Admission\Queries\CheckpointLanesQuery;
use Konventix\Admission\Queries\DoorCheckpointsQuery;
use Konventix\Admission\Queries\EntranceSetupEventQuery;
use Konventix\Admission\Queries\LabelStationsQuery;
use Konventix\Admission\Support\IssuedLabelStation;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: the Label stations tab of the Einlass page (#655,
 * D-BDG-02), mirroring the Devices tab (`EntranceDeviceController`,
 * ADR-0033) and its capability, `manage-checkpoints`. Enrol a station (the
 * token is shown once, through the session), revoke it, see its liveness and
 * its open and failed jobs, and send it a **test label** for device bring-up.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class LabelStationController
{
    use ResolvesConsoleRows;

    private const string ISSUED_KEY = 'issued_label_station';

    public function index(Request $request, string $event, ActionDispatcher $dispatcher, EntranceLookups $lookups, LabelStationLookups $jobs, ConsoleScope $scope, BrandUrl $brandUrl): Response
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);

        $doors = $dispatcher->query(DoorCheckpointsQuery::class, $summary)->orderBy('name')->orderBy('id')->get();
        $stations = $dispatcher->query(LabelStationsQuery::class, $summary)->orderByDesc('created_at')->orderByDesc('id')->get();

        $creators = $lookups->creatorNames(array_values(array_unique(array_filter(array_map(
            static fn (LabelStation $station): ?string => $station->created_by_user_id,
            $stations->all(),
        )))));
        $stats = $jobs->jobStats($summary->brand_id, array_values(array_map(static fn (LabelStation $station): string => $station->id, $stations->all())));
        $doorNames = $doors->pluck('name', 'id');
        $lanes = $dispatcher->query(CheckpointLanesQuery::class, $summary)->orderBy('sort_order')->orderBy('id')->get();
        $laneNames = $lanes->pluck('name', 'id');
        $now = CarbonImmutable::now();

        /** @var array{station_id: string, label: string, token: string, event_id: string}|null $issued */
        $issued = $request->session()->get(self::ISSUED_KEY);
        $issued = $issued !== null && $issued['event_id'] === $summary->event_id ? $issued : null;
        $brand = $scope->brand($summary->brand_id);

        return Inertia::render('admin/entrance/LabelStations', [
            'tabs' => EntranceTabsData::ofEvent($summary, 'label-stations'),
            'stations' => $stations
                ->map(fn (LabelStation $station): LabelStationRowData => LabelStationRowData::ofStation(
                    $station,
                    $station->checkpoint_id === null ? null : ($doorNames[$station->checkpoint_id] ?? null),
                    $station->created_by_user_id === null ? null : ($creators[$station->created_by_user_id] ?? null),
                    $now,
                    $stats[$station->id]['open'],
                    $stats[$station->id]['failed'],
                    $stats[$station->id]['lastFailure'],
                    $station->lane_id === null ? null : ($laneNames[$station->lane_id] ?? null),
                ))
                ->all(),
            'lanes' => $lanes->map(fn (CheckpointLane $lane): LaneOptionData => LaneOptionData::ofLane($lane))->all(),
            'checkpoints' => $doors
                ->map(fn (Checkpoint $door): CheckpointOptionData => new CheckpointOptionData($door->id, $door->name))
                ->all(),
            'defaultExpiresAt' => $this->defaultExpiry($summary, $now)->toIso8601String(),
            'issued' => $issued === null
                ? null
                : new IssuedLabelStationData($issued['station_id'], $issued['label'], $issued['token'], $brand === null ? null : $brandUrl->baseFor($brand)),
        ]);
    }

    public function store(Request $request, string $event, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);
        $data = CreateLabelStationData::validateAndCreate($request->all());

        /** @var IssuedLabelStation $issued */
        $issued = $dispatcher->dispatch(
            CreateLabelStation::class,
            $summary,
            $data->label,
            $data->checkpointId,
            $data->rotate,
            $data->expiresAtInstant(),
            $this->actorId($request),
            $data->laneId,
        );

        $request->session()->flash(self::ISSUED_KEY, [
            'event_id' => $summary->event_id,
            'station_id' => $issued->station->id,
            'label' => $issued->station->label,
            'token' => $issued->token,
        ]);

        return to_route('admin.events.entrance.label-stations', $summary->event_id);
    }

    public function revoke(string $event, string $station, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);
        $model = $dispatcher->query(LabelStationsQuery::class, $summary)->whereKey($station)->firstOrFail();

        $dispatcher->dispatch(RevokeLabelStation::class, $model);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Label station revoked.')]);

        return to_route('admin.events.entrance.label-stations', $summary->event_id);
    }

    /**
     * Moves a station: the whole event, all lanes of a door, or one lane
     * (D-BDG-13).
     */
    public function place(Request $request, string $event, string $station, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);
        $model = $dispatcher->query(LabelStationsQuery::class, $summary)->whereKey($station)->firstOrFail();
        $data = PlaceLabelStationData::validateAndCreate($request->all());

        $dispatcher->dispatch(PlaceLabelStation::class, $summary, $model, $data->checkpointId, $data->laneId);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Placement saved.')]);

        return to_route('admin.events.entrance.label-stations', $summary->event_id);
    }

    public function printOnCheckIn(Request $request, string $event, string $station, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);
        $model = $dispatcher->query(LabelStationsQuery::class, $summary)->whereKey($station)->firstOrFail();
        $enabled = $request->boolean('enabled');

        $dispatcher->dispatch(SetLabelStationPrintOnCheckIn::class, $model, $enabled);

        Inertia::flash('toast', ['type' => 'success', 'message' => $enabled
            ? __(':station prints a label on check-in.', ['station' => $model->label])
            : __(':station no longer prints on check-in.', ['station' => $model->label])]);

        return to_route('admin.events.entrance.label-stations', $summary->event_id);
    }

    public function testLabel(Request $request, string $event, string $station, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);
        $model = $dispatcher->query(LabelStationsQuery::class, $summary)->whereKey($station)->firstOrFail();

        $dispatcher->dispatch(RequestTestLabel::class, $model, $this->actorId($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Test label sent to :station.', ['station' => $model->label])]);

        return to_route('admin.events.entrance.label-stations', $summary->event_id);
    }

    /**
     * Event end plus twelve hours, never before now (as the Devices tab).
     */
    private function defaultExpiry(EventSummary $summary, CarbonImmutable $now): CarbonImmutable
    {
        $afterEvent = $summary->ends_at === null
            ? null
            : CarbonImmutable::parse($summary->ends_at->format('Y-m-d H:i:s'), $summary->timezone ?? 'UTC')->addHours(12);

        return $afterEvent !== null && $afterEvent->greaterThan($now) ? $afterEvent : $now->addHours(12);
    }

    private function actorId(Request $request): string
    {
        return (string) ($request->user() ?? abort(403))->getAuthIdentifier();
    }
}
