<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Admission\Actions\AssignDeviceLane;
use Konventix\Admission\Actions\CreateEntranceDevice;
use Konventix\Admission\Actions\RevokeEntranceDevice;
use Konventix\Admission\Actions\SetEntranceDeviceLock;
use Konventix\Admission\Data\AssignLaneData;
use Konventix\Admission\Data\CheckpointOptionData;
use Konventix\Admission\Data\CreateEntranceDeviceData;
use Konventix\Admission\Data\EntranceDeviceRowData;
use Konventix\Admission\Data\EntranceTabsData;
use Konventix\Admission\Data\IssuedDevicePairingData;
use Konventix\Admission\Data\LaneOptionData;
use Konventix\Admission\Data\SetDeviceLockData;
use Konventix\Admission\Documents\TicketQr;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesConsoleRows;
use Konventix\Admission\Lookups\EntranceLookups;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\CheckpointLane;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Queries\CheckpointLanesQuery;
use Konventix\Admission\Queries\DoorCheckpointsQuery;
use Konventix\Admission\Queries\EntranceDevicesQuery;
use Konventix\Admission\Queries\EntranceSetupEventQuery;
use Konventix\Admission\Support\IssuedDevice;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: the Devices tab of the Einlass page (entrance PWA design
 * §4.2, D-ENT-01, #328). Dispatcher-only (ADR-0015, addendum §3.3): the event
 * through `EntranceSetupEventQuery` (`manage-checkpoints`, 403, then 404
 * outside the console scope), doors and devices through their Queries, the
 * writes through `CreateEntranceDevice` and `RevokeEntranceDevice`. Only doors
 * are ever listed or offered — the console checkpoint is not a place a device
 * can be.
 *
 * The plaintext token exists in exactly one place after creation: the
 * flash entry `store()` writes for the redirect. Laravel drops it after the
 * next request, so it is shown once and gone, and it carries its event so
 * another event's tab never renders it.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class EntranceDeviceController
{
    use ResolvesConsoleRows;

    private const string ISSUED_KEY = 'issued_entrance_device';

    public function index(Request $request, string $event, ActionDispatcher $dispatcher, EntranceLookups $lookups, ConsoleScope $scope, BrandUrl $brandUrl, TicketQr $qr): Response
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);

        $doors = $dispatcher->query(DoorCheckpointsQuery::class, $summary)
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $devices = $dispatcher->query(EntranceDevicesQuery::class, $summary)
            ->whereIn('checkpoint_id', array_values(array_map(static fn (Checkpoint $door): string => $door->id, $doors->all())))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $creators = $lookups->creatorNames(array_values(array_unique(array_filter(array_map(
            static fn (EntranceDevice $device): ?string => $device->created_by_user_id,
            $devices->all(),
        )))));

        $doorNames = $doors->pluck('name', 'id');
        $lanes = $dispatcher->query(CheckpointLanesQuery::class, $summary)->orderBy('sort_order')->orderBy('id')->get();
        $laneNames = $lanes->pluck('name', 'id');
        $now = CarbonImmutable::now();

        // Flashed by `store()`: the very next request consumes it, whatever it
        // asks for. An entry issued for another event is not shown here.
        /** @var array{device_id: string, label: string, token: string, event_id: string}|null $issued */
        $issued = $request->session()->get(self::ISSUED_KEY);
        $issued = $issued !== null && $issued['event_id'] === $summary->event_id ? $issued : null;

        $brand = $scope->brand($summary->brand_id);

        return Inertia::render('admin/entrance/Devices', [
            'tabs' => EntranceTabsData::ofEvent($summary, 'devices'),
            'devices' => $devices
                ->map(fn (EntranceDevice $device): EntranceDeviceRowData => EntranceDeviceRowData::ofDevice(
                    $device,
                    $doorNames[$device->checkpoint_id] ?? null,
                    $device->created_by_user_id === null ? null : ($creators[$device->created_by_user_id] ?? null),
                    $now,
                    $device->lane_id === null ? null : ($laneNames[$device->lane_id] ?? null),
                ))
                ->all(),
            'lanes' => $lanes->map(fn (CheckpointLane $lane): LaneOptionData => LaneOptionData::ofLane($lane))->all(),
            'checkpoints' => $doors
                ->map(fn (Checkpoint $door): CheckpointOptionData => new CheckpointOptionData($door->id, $door->name))
                ->all(),
            'defaultExpiresAt' => $this->defaultExpiry($summary, $now)->toIso8601String(),
            'issued' => $issued === null
                ? null
                : IssuedDevicePairingData::ofIssued($issued, $brand === null ? null : $brandUrl->baseFor($brand), $qr),
        ]);
    }

    public function store(Request $request, string $event, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);
        $data = CreateEntranceDeviceData::validateAndCreate($request->all());

        /** @var IssuedDevice $issued */
        $issued = $dispatcher->dispatch(
            CreateEntranceDevice::class,
            $summary,
            $data->label,
            $data->checkpointId,
            $data->expiresAtInstant(),
            $this->actorId($request),
            $data->laneId,
        );

        $request->session()->flash(self::ISSUED_KEY, [
            'event_id' => $summary->event_id,
            'device_id' => $issued->device->id,
            'label' => $issued->device->label,
            'token' => $issued->token,
        ]);

        return to_route('admin.events.entrance.devices', $summary->event_id);
    }

    /**
     * Puts a scanner on a lane of its checkpoint, or back on the checkpoint
     * (D-BDG-13).
     */
    public function lane(Request $request, string $event, string $device, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);
        $model = $dispatcher->query(EntranceDevicesQuery::class, $summary)->whereKey($device)->firstOrFail();
        $data = AssignLaneData::validateAndCreate($request->all());

        $dispatcher->dispatch(AssignDeviceLane::class, $model, $data->laneId);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Lane saved.')]);

        return to_route('admin.events.entrance.devices', $summary->event_id);
    }

    /**
     * Sets, changes or removes the door's PIN lock and its idle time (#657).
     * The PIN is hashed in the Action and never flashed back.
     */
    public function lock(Request $request, string $event, string $device, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);
        $model = $dispatcher->query(EntranceDevicesQuery::class, $summary)->whereKey($device)->firstOrFail();
        $data = SetDeviceLockData::validateAndCreate($request->all());

        $dispatcher->dispatch(SetEntranceDeviceLock::class, $model, $data->pin, $data->removePin, $data->idleMinutes, $this->actorId($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('PIN lock saved. The door applies it with its next sync.')]);

        return to_route('admin.events.entrance.devices', $summary->event_id);
    }

    public function revoke(Request $request, string $event, string $device, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);

        // A device at a checkpoint of *this* event, or the URL names another
        // event's device and the console does not confirm it exists (404).
        $model = $dispatcher->query(EntranceDevicesQuery::class, $summary)
            ->whereKey($device)
            ->firstOrFail();

        $dispatcher->dispatch(RevokeEntranceDevice::class, $model, $this->actorId($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Device revoked.')]);

        return to_route('admin.events.entrance.devices', $summary->event_id);
    }

    /**
     * Event end plus twelve hours, so a device outlives the last day's
     * tear-down; never before now, or the new device would be born expired.
     */
    private function defaultExpiry(EventSummary $summary, CarbonImmutable $now): CarbonImmutable
    {
        // `ends_at` is the organiser's wall clock in the event's timezone
        // (ADR-0027), not an instant: read its digits in that zone.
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
