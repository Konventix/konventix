<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Admission\Actions\HandOverPickupFromDevice;
use Konventix\Admission\Actions\LookUpPickupFromDevice;
use Konventix\Admission\Http\Controllers\Concerns\ActsAsEntranceDevice;
use Konventix\Admission\Support\OperatorAttribution;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Fulfillment\PickupHandover;
use Konventix\Platform\Fulfillment\PickupHandoverRefusal;
use Konventix\Platform\Fulfillment\PickupHandoverResultData;
use Konventix\Platform\Fulfillment\PickupHandoverViewData;

/**
 * The door's pickup mode (ADR-0087 point 6): look a pre-order up by its
 * pickup code and hand units of it over, online, from a device whose
 * checkpoint is a pickup point. It only translates: the device's right is
 * asked first (`HandsOverAtPickupPoint`, 403 before anything else is looked
 * at), then whether anything answers the contract (503 when Commerce is not
 * bound), then the body is validated and the Action dispatched as the
 * entrance-device actor (addendum R6).
 *
 * Both are POSTs so the code — the credential whoever shows it collects with
 * — never lands in a URL or an access log; both answer `no-store` (route
 * group) because the order names its buyer. An unknown code, one of another
 * event or brand and an unpaid order are one 404 and say nothing more. A
 * refusal of the handover is a 200 with `handedOver: false`, the reason and
 * the order as it now stands — the door shows it, never an error page.
 */
final class EntrancePickupController
{
    use ActsAsEntranceDevice;

    /** What a door types or scans: `ABCD-EFGH`, with any spacing, or `KVXP1.ABCD-EFGH`. */
    private const int CODE_MAX = 64;

    public function lookup(Request $request, ActionDispatcher $dispatcher, PickupHandover $handover): JsonResponse
    {
        $device = $this->device($request);
        $door = $this->asDevice($dispatcher);

        $door->assertAllowed(LookUpPickupFromDevice::class, $device);

        if (! $handover->available()) {
            return $this->unavailable();
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:'.self::CODE_MAX],
            'operator_user_id' => ['nullable', 'ulid'],
            'operator_label' => ['nullable', 'string', 'max:'.OperatorAttribution::LABEL_MAX],
        ]);

        /** @var PickupHandoverViewData|null $view */
        $view = $door->dispatch(
            LookUpPickupFromDevice::class,
            $device,
            $validated['code'],
            $validated['operator_user_id'] ?? null,
            $validated['operator_label'] ?? null,
        );

        if ($view === null) {
            return $this->notFound();
        }

        return response()->json(['order' => $view->toArray()]);
    }

    public function handOver(Request $request, ActionDispatcher $dispatcher, PickupHandover $handover): JsonResponse
    {
        $device = $this->device($request);
        $door = $this->asDevice($dispatcher);

        $door->assertAllowed(HandOverPickupFromDevice::class, $device);

        if (! $handover->available()) {
            return $this->unavailable();
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:'.self::CODE_MAX],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.order_line_id' => ['required', 'ulid', 'distinct'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            // The line's handed-over count as the device last saw it: a retry
            // after a lost answer, or a second device, is refused instead of
            // handing the units out twice.
            'lines.*.handed_over' => ['required', 'integer', 'min:0', 'max:100000'],
            'age_confirmed' => ['sometimes', 'boolean'],
            'operator_user_id' => ['nullable', 'ulid'],
            'operator_label' => ['nullable', 'string', 'max:'.OperatorAttribution::LABEL_MAX],
        ]);

        $quantities = [];
        $seen = [];

        /** @var list<array{order_line_id: string, quantity: int|string, handed_over: int|string}> $lines */
        $lines = $validated['lines'];

        foreach ($lines as $line) {
            $quantities[$line['order_line_id']] = (int) $line['quantity'];
            $seen[$line['order_line_id']] = (int) $line['handed_over'];
        }

        /** @var PickupHandoverResultData $result */
        $result = $door->dispatch(
            HandOverPickupFromDevice::class,
            $device,
            $validated['code'],
            $quantities,
            $seen,
            (bool) ($validated['age_confirmed'] ?? false),
            $validated['operator_user_id'] ?? null,
            $validated['operator_label'] ?? null,
        );

        return match ($result->refusal) {
            PickupHandoverRefusal::NotFound => $this->notFound(),
            PickupHandoverRefusal::Unavailable => $this->unavailable(),
            default => response()->json($result->toArray()),
        };
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => __('No paid pickup order has this code at this event.')], 404);
    }

    private function unavailable(): JsonResponse
    {
        return response()->json(['message' => __('Pre-ordered goods cannot be handed over here.')], 503);
    }
}
