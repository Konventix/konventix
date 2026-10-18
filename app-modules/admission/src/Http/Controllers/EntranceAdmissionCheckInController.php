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
use Konventix\Admission\Doors\TicketTypeLabel;
use Konventix\Admission\Exceptions\ConsoleCheckInRefusedException;
use Konventix\Admission\Http\Controllers\Concerns\ActsAsEntranceDevice;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Queries\EntranceAdmissionQuery;
use Konventix\Admission\Support\OwedDoorChecks;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * Check-in and check-out from a search result (entrance PWA design §5.6).
 * It only translates: validate the body, find the admission through
 * `EntranceAdmissionQuery` (the device's brand and checkpoint event; an
 * unknown, foreign or other-event one is a 404, and the Action repeats the
 * event check under its lock), dispatch `CheckInFromDevice` as the
 * entrance-device actor (addendum R6), answer the verdict. A refusal by the
 * core is a 200 with `result: rejected` — the door shows a red screen — never
 * an error.
 */
final class EntranceAdmissionCheckInController
{
    use ActsAsEntranceDevice;

    public function checkIn(Request $request, string $admission, ActionDispatcher $dispatcher, TicketTypeLabel $typeLabel): JsonResponse
    {
        return $this->record($request, $admission, 'in', $dispatcher, $typeLabel);
    }

    public function checkOut(Request $request, string $admission, ActionDispatcher $dispatcher, TicketTypeLabel $typeLabel): JsonResponse
    {
        return $this->record($request, $admission, 'out', $dispatcher, $typeLabel);
    }

    private function record(Request $request, string $admissionId, string $direction, ActionDispatcher $dispatcher, TicketTypeLabel $typeLabel): JsonResponse
    {
        $device = $this->device($request);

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

        $door = $this->asDevice($dispatcher);

        $admission = $door->query(EntranceAdmissionQuery::class, $device)
            ->whereKey($admissionId)
            ->first();

        abort_if($admission === null, 404);

        try {
            /** @var CheckIn $checkIn */
            $checkIn = $door->dispatch(
                CheckInFromDevice::class,
                $device,
                $admission,
                $direction,
                $validated['conditions_checked'] ?? [],
                $validated['client_scan_id'],
                $validated['operator_user_id'] ?? null,
                $validated['operator_label'] ?? null,
                // Date facade, not Carbon::parse: the app runs on CarbonImmutable.
                // UTC, because the column is a naive timestamp and an offset
                // would be stored as its wall clock.
                isset($validated['scanned_at']) ? Date::parse($validated['scanned_at'])->utc() : now(),
            );
        } catch (ConsoleCheckInRefusedException $refused) {
            // The answers do not match what the ticket owes: nothing was written.
            throw ValidationException::withMessages(['conditions_checked' => $refused->getMessage()]);
        }

        return response()->json(EntranceVerdictData::of(
            $checkIn,
            $admission,
            $typeLabel->of($admission),
            ! $checkIn->wasRecentlyCreated,
        )->toArray());
    }
}
