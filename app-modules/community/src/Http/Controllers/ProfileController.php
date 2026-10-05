<?php

declare(strict_types=1);

namespace Konventix\Community\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Queries\ProfileQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Interactions\InteractionsReader;
use Konventix\Platform\Interactions\Subjects;

/**
 * `GET /u/{username}` — Community's first routed page, the brand-hosted
 * account page ADR-0051 §7 promised and ADR-0052 gave a visibility gate to.
 *
 * Dispatcher-only (spec 0.21.0 D1): the read is `ProfileQuery`, which holds
 * the whole gate through `ProfileAccess`. A guest reads as
 * `Actor::system('community:public')`, which the Query treats as no viewer;
 * every refusal is a 404 — never 403, never a login redirect, because the
 * route is deliberately not in an `auth` group.
 *
 * `viewerIsMember` — read off the Query's row (`viewer_is_member`, the
 * `internal` check) — decides comment-eligibility: ADR-0052 §2, comments
 * stay internal-scope regardless of the page's own visibility. `comments`
 * is computed ONLY when the viewer passes that same check: a guest or
 * non-member on a `public` profile gets `comments: null` and the page
 * renders no comments section at all — the interactions endpoints 404 them
 * the same way (`ProfileSubjectType`).
 */
final class ProfileController
{
    public function show(Request $request, string $username, ActionDispatcher $dispatcher): Response
    {
        $viewer = $request->user();
        $reader = $viewer === null ? $dispatcher->as(Actor::system('community:public')) : $dispatcher;

        try {
            $profile = $reader->query(ProfileQuery::class, $username)->firstOrFail();
        } catch (AuthorizationDenied) {
            abort(404);
        }

        $member = $profile->member;
        abort_unless($member instanceof CommunityMember, 404);

        $viewerIsMember = (bool) $profile->getAttribute('viewer_is_member');

        $viewerId = $viewer?->getAuthIdentifier();
        $viewerId = $viewerId === null ? null : (string) $viewerId;

        $canReport = $viewerIsMember && ! ($viewerId !== null && $profile->getKey() === $viewerId);

        return Inertia::render('community/Profile', [
            'profile' => [
                'username' => $profile->username,
                'displayName' => $profile->display_name,
                'tagline' => $profile->tagline,
                'statusEmoji' => $profile->status_emoji,
                'socialLinks' => $profile->social_links ?? (object) [],
                'avatarUrl' => $member->avatar_url,
                'bannerUrl' => $member->banner_url,
                'memberSince' => $member->member_since->toDateString(),
                'isSelf' => $viewerId !== null && $profile->getKey() === $viewerId,
            ],
            'viewerIsMember' => $viewerIsMember,
            // The wall is Platform's (ADR-0076): the first page is embedded for
            // SSR and the thread component loads the rest. The wall's id is the
            // account ULID, so it goes out only to a member, who may address
            // the endpoint with it (ADR-0065).
            'comments' => $viewerIsMember
                ? app(InteractionsReader::class)->commentPage(
                    app(Subjects::class)->resolve('community', 'profile', $profile->getKey(), $viewer),
                    $viewer,
                )->toArray()
                : null,
            'commentSubjectId' => $viewerIsMember ? $profile->getKey() : null,
            // A member reports someone else's page through Platform's endpoint;
            // like the wall's id, the target's id goes out only to a member who
            // may use it (ADR-0065). Never offered on one's own page.
            'canReport' => $canReport,
            'reportSubjectId' => $canReport ? $profile->getKey() : null,
        ]);
    }
}
