<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Actions\RefundOrder;
use Konventix\Commerce\Data\CommerceOrderStateData;
use Konventix\Commerce\Data\RefundOrderData;
use Konventix\Commerce\Exceptions\OrderRefusedException;
use Konventix\Commerce\Exceptions\ProviderRefusedRefundException;
use Konventix\Commerce\Exceptions\RefundEventRelayFailedException;
use Konventix\Commerce\Exceptions\RefundOutcomeUnclearException;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Queries\OrdersToRefundQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\DryRun\DryRunContext;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Concerns\ResolvesApiActor;
use Konventix\Platform\Money\MoneyLimitExceeded;
use Konventix\Platform\Money\MoneyMovementUnclear;

/**
 * The refund through the token API (#744, ADR-0037, #743): the console's
 * `OrderAdminController::refund` over the same Query and Action. Whole order,
 * or the lines and quantities named; the server computes the amount, none
 * travels with the request.
 *
 * Money: the Action charges the order's refund to the token's limit before the
 * provider is asked (default limit 0 refuses), so this controller never checks
 * it; it dispatches through `ActionDispatcher` and passes no user id (the audit
 * names the token from the ambient actor, `ResolvesApiActor`). The same refund
 * asked again while the first is in flight or unclear is a 409
 * `money_movement_unclear`. API only, no MCP tool: a model moves no money.
 *
 * `?dryRun=true` computes and asks the limit, calls no provider, writes nothing
 * and answers the verdict in `moneyLimit`.
 */
final class OrderRefundApiController
{
    use ResolvesApiActor;

    #[Endpoint(
        summary: 'Send the money of an order back (the whole order or the named lines); counts against the token\'s money limit',
        errors: ['validation_failed', 'money_limit_exceeded', 'money_movement_unclear'],
        request: RefundOrderData::class,
    )]
    #[Returns(data: CommerceOrderStateData::class, extra: ['moneyLimit' => 'object'])]
    public function refund(Request $request, string $order, ActionDispatcher $dispatcher, DryRunContext $dryRun): JsonResponse
    {
        abort_unless(Str::isUlid($order), 404);

        /** @var Order $model */
        $model = $dispatcher->query(OrdersToRefundQuery::class, [(string) $request->attributes->get('brand')->getKey()])->whereKey($order)->firstOrFail();
        $data = RefundOrderData::validateAndCreate($request->all());

        try {
            $dispatcher->dispatch(
                RefundOrder::class,
                order: $model,
                reasonCode: $data->reasonCode->value,
                reasonNote: $data->reasonNote,
                // A token has no user id: the audit entry names the token (ADR-0073).
                actorUserId: $this->actorUserId(),
                creditLines: $data->creditLines(),
                stockReleases: $data->stockReleaseLines(),
            );
        } catch (ProviderRefusedRefundException $e) {
            throw ValidationException::withMessages([
                'order' => $e->isConfigurationProblem
                    ? __(
                        'This brand\'s :provider account is not usable: :message Nothing was refunded — check the settlement account\'s credentials before trying again.',
                        ['provider' => $e->provider, 'message' => $e->getMessage()],
                    )
                    : __(
                        'The payment provider refused the refund: :message Nothing was recorded here — check the payment in the provider dashboard and reconcile the order by hand if the money did go back.',
                        ['message' => $e->getMessage()],
                    ),
            ]);
        } catch (RefundEventRelayFailedException $e) {
            // The refund is recorded and the money is on its way back; only the fan-out inside Konventix failed
            // (`RefundOrder` audited it with `announcement_failed`). Reported, and answered as the success it is.
            report($e);
        } catch (RefundOutcomeUnclearException $e) {
            // The provider may have refunded and the answer was lost, or the books failed after it answered. The
            // money may have moved: a fixed 409, never the cause (the Action logged it), and no 422 for the
            // idempotency store to keep. The ledger row stays `reserved`, so the same refund asked again is refused too.
            report($e);

            throw MoneyMovementUnclear::afterProviderWasAsked();
        } catch (MoneyLimitExceeded|MoneyMovementUnclear $e) {
            // The token's limit answers 403 and a repeated, unclear refund 409, each with its own code.
            throw $e;
        } catch (OrderRefusedException $e) {
            // The Action's own refusals (a check-in, an unpaid order, a bad selection): nothing moved. Any other
            // failure before the provider is not caught: the ordinary 500 path, with no raw text.
            throw ValidationException::withMessages(['order' => $e->getMessage()]);
        }

        $answer = ['data' => CommerceOrderStateData::ofOrder($model->refresh())->toArray()];

        if ($dryRun->active() && isset($dryRun->notes()['moneyLimit'])) {
            $answer['moneyLimit'] = $dryRun->notes()['moneyLimit'];
        }

        return response()->json($answer);
    }
}
