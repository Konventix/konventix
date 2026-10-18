<?php

declare(strict_types=1);

namespace Konventix\Messaging\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Konventix\Messaging\Actions\RegisterPushSubscription;
use Konventix\Messaging\Actions\RemovePushSubscription;
use Konventix\Messaging\Data\PushSubscriptionData;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandContext;

/**
 * Device subscription endpoints (ADR-0041 point 7): the browser registers
 * its `PushSubscription` here after the user grants permission on the
 * notification settings page, and removes it when they switch push off.
 * Rows are keyed (recipient, endpoint) — re-subscribing the same endpoint
 * refreshes its keys rather than duplicating the device. The writes are
 * `RegisterPushSubscription` and `RemovePushSubscription` (ADR-0015).
 *
 * Each row remembers the host it was made on and that host's brand (#485):
 * an endpoint is bound to one origin, so the brand site and the admin
 * console in the same browser are two rows, and the channel picks between
 * them. The browser re-posts a live subscription once per session, which
 * fills these in for rows created before they existed.
 */
class PushSubscriptionsController
{
    public function store(PushSubscriptionData $data, Request $request, BrandContext $brands, ActionDispatcher $dispatcher): JsonResponse
    {
        $dispatcher->dispatch(
            RegisterPushSubscription::class,
            (string) $request->user()->getKey(),
            $data,
            $request->getHost(),
            // Null on the admin host: the console runs as the operator.
            $brands->id(),
            self::deviceKey($request, $data->device),
        );

        return response()->json(['subscribed' => true], 201);
    }

    /**
     * Groups the origins of one browser: the same agent string and machine
     * hint on the brand site and the console is one device. Only the hash
     * is kept — neither the agent nor the hint is stored.
     *
     * A heuristic, and it errs the safe way where it can: a hint that
     * changes (another screen, a browser update) splits one browser into
     * two devices, which costs a duplicate notification until both origins
     * re-register. Two machines alike in every hinted value would merge
     * into one device and one of them could miss a push — which is why the
     * hint carries more than the agent.
     */
    private static function deviceKey(Request $request, ?string $hint): ?string
    {
        $agent = (string) $request->userAgent();

        if ($agent === '') {
            return null;
        }

        return hash('sha256', $hint === null || $hint === '' ? $agent : $agent.'|'.$hint);
    }

    public function destroy(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $endpoint = $request->input('endpoint');

        if (! is_string($endpoint) || $endpoint === '') {
            throw ValidationException::withMessages(['endpoint' => __('An endpoint is required.')]);
        }

        $dispatcher->dispatch(RemovePushSubscription::class, (string) $request->user()->getKey(), $endpoint);

        return response()->json(['subscribed' => false]);
    }
}
