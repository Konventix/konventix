<?php

declare(strict_types=1);

namespace Konventix\Community\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Community\Actions\HideProfile;
use Konventix\Community\Actions\UnhideProfile;
use Konventix\Community\Data\BlockableBrandData;
use Konventix\Community\Data\BlockProfileData;
use Konventix\Community\Data\HiddenProfileData;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Profiles\ModerationReach;
use Konventix\Community\Queries\BlockableProfileQuery;
use Konventix\Community\Queries\HiddenProfilesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: the profiles a moderator blocked (#110), and the way back.
 * Console copy; ADR-0015: every read is a Query and every write an Action, so
 * the capability and the scope are the dispatcher's, not this controller's.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class HiddenProfilesController
{
    private const int PER_PAGE = 25;

    public function index(ActionDispatcher $dispatcher): Response
    {
        $profiles = $dispatcher->query(HiddenProfilesQuery::class)->paginate(self::PER_PAGE)->withQueryString();
        $brandNames = app(ConsoleScope::class)->brandNames();
        $reach = app(ModerationReach::class)->brandIds() ?? [];

        return Inertia::render('admin/community/Profiles', [
            'brands' => BlockableBrandData::collect(array_map(static fn (string $id): BlockableBrandData => new BlockableBrandData($id, $brandNames[$id] ?? '—'), $reach)),
            'profiles' => $profiles->through(
                static fn (CommunityMember $member): array => HiddenProfileData::ofMember($member, $brandNames[$member->brand_id] ?? '—')->toArray(),
            ),
        ]);
    }

    /**
     * Blocks a profile by handle on one brand (#737), for a moderator who
     * found the person without a report. The Query finds the member inside the
     * moderator's reach; the Action is the same one a resolved report runs, so
     * the block, the notice and the audit entry are the same.
     */
    public function store(Request $request, string $brand, ActionDispatcher $dispatcher): RedirectResponse
    {
        $data = BlockProfileData::validateAndCreate($request->all());

        /** @var CommunityMember|null $member */
        $member = $dispatcher->query(BlockableProfileQuery::class, $brand, null, $data->username)->first();

        if ($member === null) {
            throw ValidationException::withMessages(['username' => __('No profile with this username on this brand.')]);
        }

        $dispatcher->dispatch(HideProfile::class, $member->user_id, $brand, $data->reason, (string) $request->user()?->getKey());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile blocked.')]);

        return back();
    }

    public function destroy(Request $request, string $brand, string $user, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(UnhideProfile::class, $user, $brand, (string) $request->user()?->getKey());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile unblocked.')]);

        return back();
    }
}
