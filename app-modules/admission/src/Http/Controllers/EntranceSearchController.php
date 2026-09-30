<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Admission\Actions\SearchEntranceAdmissions;
use Konventix\Admission\Events\EntranceSearchPerformed;
use Konventix\Admission\Http\Middleware\EnsureEntranceDevice;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Support\OperatorAttribution;

/**
 * The door's name search endpoint (entrance PWA design §5.5). The one entrance
 * response that carries names, so `NoStoreResponses` (route group) marks it `no-store` and it is rate-limited per
 * device (`admission-entrance-search`, registered in the service provider).
 * The query is validated and handed to the action; it is never logged,
 * audited or echoed back.
 */
final class EntranceSearchController
{
    public function __invoke(Request $request, SearchEntranceAdmissions $search): JsonResponse
    {
        /** @var EntranceDevice $device */
        $device = $request->attributes->get(EnsureEntranceDevice::ATTRIBUTE);

        $validated = $request->validate([
            'q' => ['required', 'string', 'min:'.SearchEntranceAdmissions::MIN_LENGTH, 'max:64', static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && mb_strlen(ltrim(trim($value), '@')) < SearchEntranceAdmissions::MIN_LENGTH) {
                    $fail('The search needs at least '.SearchEntranceAdmissions::MIN_LENGTH.' characters.');
                }
            }],
            'operator_user_id' => ['nullable', 'string', 'max:26'],
            'operator_label' => ['nullable', 'string', 'max:60'],
        ]);

        $results = $search->handle($device, $validated['q']);

        $checkpoint = Checkpoint::withoutBrandScope()
            ->where('brand_id', $device->brand_id)
            ->whereKey($device->checkpoint_id)
            ->firstOrFail();

        // Same rule as on a scan (Task 3.3): a user id is kept only for crew of
        // this event, otherwise the whole claim is dropped, label included.
        $operator = (new OperatorAttribution)->resolve(
            $device->brand_id,
            $checkpoint->event_id,
            $validated['operator_user_id'] ?? null,
            $validated['operator_label'] ?? null,
        );

        event(new EntranceSearchPerformed(
            deviceId: $device->id,
            checkpointId: $checkpoint->id,
            eventId: $checkpoint->event_id,
            brandId: $device->brand_id,
            operatorUserId: $operator['user_id'],
            operatorLabel: $operator['label'],
            resultCount: count($results),
        ));

        return response()->json(['results' => array_map(static fn ($result): array => $result->toArray(), $results)]);
    }
}
