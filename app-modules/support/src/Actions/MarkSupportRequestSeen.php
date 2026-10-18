<?php

declare(strict_types=1);

namespace Konventix\Support\Actions;

use BackedEnum;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Support\Actions\Concerns\ChecksSupportScope;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Models\SupportRequest;

/**
 * Opening a request as the first staff member moves it `received → seen`
 * (design §9.2). The move used to run inside the detail page's GET through
 * `TransitionSupportRequest`, for anybody holding `support.view-requests`;
 * it is its own Action so that a viewer without triage keeps performing it
 * without being able to triage anything else (addendum §4).
 *
 * It only ever makes that one move, through `TransitionSupportRequest` — so
 * the move is audited, the metric counts it, and
 * `support_requests_unseen_oldest_age_seconds` stops running for the report.
 * A request that is no longer `received` is left alone, so the second and
 * hundredth open emit nothing.
 */
final class MarkSupportRequestSeen implements AuthorizesRows, AuthorizingAction
{
    use ChecksSupportScope;

    public function __construct(private readonly TransitionSupportRequest $transition) {}

    public static function capability(): BackedEnum
    {
        return Permission::ViewRequests;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(SupportRequest $request, ?string $actorUserId = null): SupportRequest
    {
        if ($request->state !== SupportRequestState::Received) {
            return $request;
        }

        return $this->transition->handle($request, SupportRequestState::Seen, $actorUserId);
    }
}
