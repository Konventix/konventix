<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Admission\Actions\CreateEntranceDevice;
use Konventix\Admission\Actions\RevokeEntranceDevice;
use Konventix\Admission\Data\CheckpointOptionData;
use Konventix\Admission\Data\CreateEntranceDeviceData;
use Konventix\Admission\Data\EntranceDeviceRowData;
use Konventix\Admission\Data\EntranceTabsData;
use Konventix\Admission\Data\IssuedDevicePairingData;
use Konventix\Admission\Documents\TicketQr;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Models\Person;
use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: the Devices tab of the Einlass page (entrance PWA design
 * §4.2, D-ENT-01, #328). Route middleware already requires the admin host,
 * auth and `platform.access-admin`; here the capability comes first (403),
 * then the event's scope (404). Only doors are ever listed or offered — the
 * console checkpoint is not a place a device can be.
 *
 * The plaintext token exists in exactly one place after creation: the
 * flash entry `store()` writes for the redirect. Laravel drops it after the
 * next request, so it is shown once and gone, and it carries its event so
 * another event's tab never renders it.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class EntranceDeviceController
{
    use ScopesToOperator;

    private const string ISSUED_KEY = 'issued_entrance_device';

    public function index(Request $request, string $event, ConsoleScope $scope, BrandUrl $brandUrl, TicketQr $qr): Response
    {
        Gate::authorize(Permission::ManageCheckpoints->value);

        $summary = $this->findEventSummary($event);

        $doors = Checkpoint::withoutBrandScope()
            ->doors()
            ->where('brand_id', $summary->brand_id)
            ->where('event_id', $summary->event_id)
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $devices = EntranceDevice::withoutBrandScope()
            ->where('brand_id', $summary->brand_id)
            ->whereIn('checkpoint_id', $doors->pluck('id')->all())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $creators = Person::query()
            ->whereIn('id', $devices->pluck('created_by_user_id')->filter()->unique()->values()->all())
            ->pluck('display_name', 'id');

        $doorNames = $doors->pluck('name', 'id');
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
                ))
                ->all(),
            'checkpoints' => $doors
                ->map(fn (Checkpoint $door): CheckpointOptionData => new CheckpointOptionData($door->id, $door->name))
                ->all(),
            'defaultExpiresAt' => $this->defaultExpiry($summary, $now)->toIso8601String(),
            'issued' => $issued === null
                ? null
                : IssuedDevicePairingData::ofIssued($issued, $brand === null ? null : $brandUrl->baseFor($brand), $qr),
        ]);
    }

    public function store(Request $request, string $event, CreateEntranceDevice $create): RedirectResponse
    {
        Gate::authorize(Permission::ManageCheckpoints->value);

        $summary = $this->findEventSummary($event);
        $data = CreateEntranceDeviceData::validateAndCreate($request->all());

        $issued = $create->handle(
            $summary->brand_id,
            $summary->event_id,
            $data->label,
            $data->checkpointId,
            $data->expiresAtInstant(),
            $this->actorId($request),
        );

        $request->session()->flash(self::ISSUED_KEY, [
            'event_id' => $summary->event_id,
            'device_id' => $issued->device->id,
            'label' => $issued->device->label,
            'token' => $issued->token,
        ]);

        return to_route('admin.events.entrance.devices', $summary->event_id);
    }

    public function revoke(Request $request, string $event, string $device, RevokeEntranceDevice $revoke): RedirectResponse
    {
        Gate::authorize(Permission::ManageCheckpoints->value);

        $summary = $this->findEventSummary($event);

        $model = EntranceDevice::withoutBrandScope()
            ->where('brand_id', $summary->brand_id)
            ->whereKey($device)
            ->firstOrFail();

        // The device must sit at a door of *this* event, or the URL names
        // another event's device and the console does not confirm it exists.
        abort_unless(
            Checkpoint::withoutBrandScope()
                ->where('brand_id', $summary->brand_id)
                ->where('event_id', $summary->event_id)
                ->whereKey($model->checkpoint_id)
                ->exists(),
            404,
        );

        $revoke->handle($model, $this->actorId($request));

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
