<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\CheckInFromDevice;
use Konventix\Admission\Data\EntranceVerdictData;
use Konventix\Admission\Exceptions\ConsoleCheckInRefusedException;
use Konventix\Admission\Http\Middleware\EnsureEntranceDevice;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\RegistrationSummary;
use Konventix\Admission\Support\OwedDoorChecks;

/**
 * Check-in and check-out from a search result (entrance PWA design §5.6).
 * It only translates: validate the body, find the admission in the device's
 * brand (an unknown or foreign one is a 404, and the action repeats the
 * event check under its lock), call `CheckInFromDevice`, answer the verdict.
 * A refusal by the core is a 200 with `result: rejected` — the door shows a
 * red screen — never an error.
 */
final class EntranceAdmissionCheckInController
{
    public function checkIn(Request $request, string $admission, CheckInFromDevice $action): JsonResponse
    {
        return $this->record($request, $admission, 'in', $action);
    }

    public function checkOut(Request $request, string $admission, CheckInFromDevice $action): JsonResponse
    {
        return $this->record($request, $admission, 'out', $action);
    }

    private function record(Request $request, string $admissionId, string $direction, CheckInFromDevice $action): JsonResponse
    {
        /** @var EntranceDevice $device */
        $device = $request->attributes->get(EnsureEntranceDevice::ATTRIBUTE);

        $validated = $request->validate([
            'client_scan_id' => ['required', 'string', 'max:64'],
            'scanned_at' => ['nullable', 'date'],
            'operator_user_id' => ['nullable', 'string', 'max:26'],
            'operator_label' => ['nullable', 'string', 'max:60'],
            'conditions_checked' => ['nullable', 'array', 'max:20'],
            'conditions_checked.*.key' => ['required', 'string', 'max:64'],
            'conditions_checked.*.outcome' => ['required', Rule::in(OwedDoorChecks::OUTCOMES)],
            'conditions_checked.*.source' => ['nullable', Rule::in(['event'])],
        ]);

        $admission = Admission::withoutBrandScope()
            ->where('brand_id', $device->brand_id)
            ->whereKey($admissionId)
            ->first();

        abort_if($admission === null, 404);

        $alreadyRecorded = CheckIn::withoutBrandScope()
            ->where('brand_id', $device->brand_id)
            ->where('client_scan_id', $validated['client_scan_id'])
            ->exists();

        try {
            $checkIn = $action->handle(
                device: $device,
                admission: $admission,
                direction: $direction,
                conditionsChecked: $validated['conditions_checked'] ?? [],
                clientScanId: $validated['client_scan_id'],
                operatorUserId: $validated['operator_user_id'] ?? null,
                operatorLabel: $validated['operator_label'] ?? null,
                // Date facade, not Carbon::parse: the app runs on CarbonImmutable.
                // UTC, because the column is a naive timestamp and an offset
                // would be stored as its wall clock.
                at: isset($validated['scanned_at']) ? Date::parse($validated['scanned_at'])->utc() : now(),
            );
        } catch (ConsoleCheckInRefusedException $refused) {
            // The answers do not match what the ticket owes: nothing was written.
            throw ValidationException::withMessages(['conditions_checked' => $refused->getMessage()]);
        }

        $typeName = $admission->registration_id === null ? null : RegistrationSummary::withoutBrandScope()
            ->where('brand_id', $device->brand_id)
            ->where('registration_id', $admission->registration_id)
            ->value('type_name');

        return response()->json(EntranceVerdictData::of(
            $checkIn,
            $admission,
            is_string($typeName) && $typeName !== '' ? $typeName : $admission->role,
            $alreadyRecorded,
        )->toArray());
    }
}
