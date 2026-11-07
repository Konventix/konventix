<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Commerce\Actions\UpdateCommerceBrandSettings;
use Konventix\Commerce\Actions\UpdateWaitingRoomSettings;
use Konventix\Commerce\Data\CommerceBrandSettingsData;
use Konventix\Commerce\Data\CommerceEventStatsData;
use Konventix\Commerce\Data\CommerceSettlementAccountData;
use Konventix\Commerce\Data\WaitingRoomSettingsData;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Orders\EventCommerceStats;
use Konventix\Commerce\Queries\CommerceBrandSettingsQuery;
use Konventix\Commerce\Queries\EventCreditNotesQuery;
use Konventix\Commerce\Queries\EventOrdersQuery;
use Konventix\Commerce\Queries\OrderPaymentsQuery;
use Konventix\Commerce\Queries\SettlementAccountsQuery;
use Konventix\Commerce\Queries\WaitingRoomSettingsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Models\Brand;

/**
 * A brand's Commerce settings and money figures through the token API (#744):
 * the settlement accounts (read only), the brand's Commerce settings and
 * waiting room, and the money numbers of an event, each over the console's own
 * Query.
 *
 * Operator decision 2026-11-06: nothing here changes where money goes. The
 * settlement account list names the provider and whether it is offered, never
 * a bank detail, a provider account id or a key; connecting, correcting and
 * disconnecting an account, and every provider secret, stay in the console.
 */
final class CommerceSettingsApiController
{
    #[Endpoint(summary: 'List the settlement accounts of the brand: provider, label and whether it is offered; no bank details, no keys', query: ['limit' => 'int', 'cursor' => 'string'])]
    #[Returns(list: true, data: CommerceSettlementAccountData::class)]
    public function settlementAccounts(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $page = $dispatcher->query(SettlementAccountsQuery::class, [$this->brandId($request)])
            ->whereNull('disconnected_at')
            ->orderBy('connected_at')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (SettlementAccount $account): array => CommerceSettlementAccountData::ofModel($account)->toArray());
    }

    #[Endpoint(summary: 'The brand\'s Commerce settings: the repayment window of a reversed payment and the preferred payment method')]
    #[Returns(data: CommerceBrandSettingsData::class)]
    public function brandSettings(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $row = $dispatcher->query(CommerceBrandSettingsQuery::class, [$this->brandId($request)])->first();

        return response()->json(['data' => CommerceBrandSettingsData::ofRow($row)->toArray()]);
    }

    #[Endpoint(summary: 'The brand\'s waiting-room settings: arrivals admitted per call and how long an admission lasts')]
    #[Returns(data: WaitingRoomSettingsData::class)]
    public function waitingRoom(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $row = $dispatcher->query(WaitingRoomSettingsQuery::class, [$this->brandId($request)])->first();

        return response()->json(['data' => WaitingRoomSettingsData::ofRow($row)->toArray()]);
    }

    /** The repayment window is required; the preferred payment method only changes when sent (null clears it). */
    #[Endpoint(summary: 'Change the brand\'s Commerce settings', errors: ['validation_failed'], request: CommerceBrandSettingsData::class)]
    #[Returns(data: CommerceBrandSettingsData::class)]
    public function updateBrandSettings(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        // The Query carries the capability: 403 before validation.
        $dispatcher->query(CommerceBrandSettingsQuery::class, [$this->brandId($request)]);
        $dispatcher->dispatch(UpdateCommerceBrandSettings::class, $this->brand($request), CommerceBrandSettingsData::validateAndCreate($request->all()));

        return $this->brandSettings($request, $dispatcher);
    }

    #[Endpoint(summary: 'Change the brand\'s waiting-room settings', errors: ['validation_failed'], request: WaitingRoomSettingsData::class)]
    #[Returns(data: WaitingRoomSettingsData::class)]
    public function updateWaitingRoom(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $dispatcher->query(WaitingRoomSettingsQuery::class, [$this->brandId($request)]);
        $dispatcher->dispatch(UpdateWaitingRoomSettings::class, $this->brand($request), WaitingRoomSettingsData::validateAndCreate($request->all()));

        return $this->waitingRoom($request, $dispatcher);
    }

    /** Per currency, never added across currencies; an event of another brand reads as no orders. */
    #[Endpoint(summary: 'The money numbers of an event: paid and refunded, still owed, reversed')]
    #[Returns(data: CommerceEventStatsData::class)]
    public function eventStats(Request $request, string $event, ActionDispatcher $dispatcher, EventCommerceStats $stats): JsonResponse
    {
        $brandIds = [$this->brandId($request)];

        return response()->json(['data' => $stats->forEvent(
            $dispatcher->query(EventOrdersQuery::class, $brandIds, $event),
            $dispatcher->query(EventOrdersQuery::class, $brandIds, $event, true),
            $dispatcher->query(EventCreditNotesQuery::class, $brandIds, $event),
            $dispatcher->query(OrderPaymentsQuery::class, $brandIds),
        )->toArray()]);
    }

    private function brand(Request $request): Brand
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        return $brand;
    }

    private function brandId(Request $request): string
    {
        return (string) $this->brand($request)->getKey();
    }
}
