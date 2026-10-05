<?php

declare(strict_types=1);

namespace Konventix\Community\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Community\Actions\UnhideProfile;
use Konventix\Community\Data\HiddenProfileData;
use Konventix\Community\Models\CommunityMember;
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

        return Inertia::render('admin/community/Profiles', [
            'profiles' => $profiles->through(
                static fn (CommunityMember $member): array => HiddenProfileData::ofMember($member, $brandNames[$member->brand_id] ?? '—')->toArray(),
            ),
        ]);
    }

    public function destroy(Request $request, string $brand, string $user, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(UnhideProfile::class, $user, $brand, (string) $request->user()?->getKey());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile unblocked.')]);

        return back();
    }
}
