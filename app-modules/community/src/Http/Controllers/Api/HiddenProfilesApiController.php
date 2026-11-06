<?php

declare(strict_types=1);

namespace Konventix\Community\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Community\Actions\HideProfile;
use Konventix\Community\Actions\UnhideProfile;
use Konventix\Community\Data\HiddenProfileData;
use Konventix\Community\Http\Controllers\Api\Concerns\ResolvesCommunityRooms;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Queries\BlockableProfileQuery;
use Konventix\Community\Queries\HiddenProfilesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;

/**
 * The profiles a moderator blocked on a brand, and the way back, through the
 * token API (#737): `HiddenProfilesController` over the same Query and Action.
 * Both hold the capability and the console-scope reach (`ModerationReach`:
 * inside the scope, Community on); the path's brand narrows them further.
 * Unblocking is idempotent and answers 204 whether or not the person was
 * blocked, as the console does, so it says nothing the list does not. The
 * owner is not notified by unblocking (the Action sends nothing).
 */
final class HiddenProfilesApiController
{
    use ResolvesCommunityRooms;

    #[Endpoint(summary: 'List the profiles blocked on a brand, newest block first, with the reason the owner was shown')]
    #[Returns(list: true, data: HiddenProfileData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $this->brand($request);
        $page = $dispatcher->query(HiddenProfilesQuery::class, (string) $brand->getKey())
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (CommunityMember $member): array => HiddenProfileData::ofMember($member, $brand->name)->toArray());
    }

    #[Endpoint(summary: 'Block a profile on a brand with a reason the owner is shown; blocking a blocked profile keeps the first block', requestShape: ['reason' => 'string'], noContent: true)]
    public function store(Request $request, string $user, ActionDispatcher $dispatcher): Response
    {
        $brandId = (string) $this->brand($request)->getKey();
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:'.HideProfile::MAX_REASON_LENGTH]])['reason'];

        // A person Community knows on this brand, inside the token's reach: else 404.
        $member = $dispatcher->query(BlockableProfileQuery::class, $brandId, $user)->firstOrFail();

        $dispatcher->dispatch(HideProfile::class, $member->user_id, $brandId, $reason, $this->actorUserId());

        return response()->noContent();
    }

    #[Endpoint(summary: 'Lift the block of a profile on a brand', noContent: true)]
    public function destroy(Request $request, string $user, ActionDispatcher $dispatcher): Response
    {
        $dispatcher->dispatch(UnhideProfile::class, $user, (string) $this->brand($request)->getKey(), $this->actorUserId());

        return response()->noContent();
    }
}
