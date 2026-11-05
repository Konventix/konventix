<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Controllers;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Identity\Actions\DeleteOwnAccount;
use Konventix\Identity\Actions\SetConsoleShortcuts;
use Konventix\Identity\Actions\UpdateOwnProfile;
use Konventix\Identity\Data\ConsoleShortcutsData;
use Konventix\Identity\Data\ProfileUpdateData;
use Konventix\Identity\Http\Requests\ProfileDeleteRequest;
use Konventix\Identity\Models\User;
use Konventix\Identity\Queries\MyMembershipQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Slots\SlotRegistry;

class ProfileController
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request, MediaLibrary $media, SlotRegistry $slots, ActionDispatcher $dispatcher): Response
    {
        $user = $request->user();

        return Inertia::render('settings/Profile', [
            'mustVerifyEmail' => $user instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
            'profile' => [
                'name' => $user->name,
                'email' => $user->email,
                'username' => $user->username,
                'tagline' => $user->tagline,
                'statusEmoji' => $user->status_emoji,
                'socialLinks' => $user->social_links ?? (object) [],
                'visibility' => $user->profile_visibility->value,
                // ADR-0064 §1: the opt-in to be named on event attendee lists.
                'listedInAttendees' => $user->listed_in_attendees,
                // ADR-0089 §1: the opt-in to be named on an event's public seat plan.
                'showSeatPublicly' => $user->show_seat_publicly,
                // The zone every system timestamp is shown in (#243), or
                // null for an account that has never chosen one — which the
                // select offers as "Browser (…)" and the helper answers with
                // the reader's own browser zone.
                'timezone' => $user->timezone,
                // ADR-0068 §4: null follows the brand's language — the
                // select's "Default (…)" option.
                'locale' => $user->locale,
            ],
            // D-SRC-13/14, #677: the switch for the console's plain-key
            // shortcuts. Offered only where the console lives: the admin host,
            // which resolves an operator and no brand (the same test that
            // shares the `admin` prop). Brand hosts show no such control.
            'consoleShortcuts' => app(OperatorContext::class)->hasOperator()
                ? ['enabled' => $user->preferences->consoleShortcuts]
                : null,
            'membershipImages' => $this->membershipImages($dispatcher, $media),
            'steamAvatarUrl' => $this->steamAvatarUrl($user),
            // Modules contribute to the settings page without Identity knowing
            // them (ADR-0003 enforcement point 3): Community adds the link to
            // the public profile and the notice of a moderator's block.
            'slots' => $slots->for('settings.profile')
                ->map(fn (array $entry): array => [
                    'module' => $entry['module'],
                    'component' => $entry['component'],
                    'props' => $entry['props'],
                ])
                ->all(),
        ]);
    }

    /**
     * The avatar url on the user's linked Steam identity, if any — not the
     * brand-copied avatar (`membershipImages.avatarUrl`), the source Task
     * 5's "Use my Steam avatar" button offers to copy from.
     */
    private function steamAvatarUrl(User $user): ?string
    {
        return $user->socialIdentities()->where('provider', 'steam')->first()?->avatar_url;
    }

    /**
     * The current brand membership's avatar/banner URLs (ADR-0051 §1) — both
     * null when there is no brand in context or the account has not yet
     * become a member here.
     *
     * @return array{avatarUrl: string|null, bannerUrl: string|null}
     */
    private function membershipImages(ActionDispatcher $dispatcher, MediaLibrary $media): array
    {
        $membership = $dispatcher->query(MyMembershipQuery::class)->first();

        if ($membership === null) {
            return ['avatarUrl' => null, 'bannerUrl' => null];
        }

        return [
            'avatarUrl' => $this->urlOrNull($media, $membership->avatar_media_id),
            'bannerUrl' => $this->urlOrNull($media, $membership->banner_media_id),
        ];
    }

    private function urlOrNull(MediaLibrary $media, ?string $mediaId): ?string
    {
        return $mediaId === null ? null : ($media->urlFor($mediaId, 'thumb') ?? $media->urlFor($mediaId));
    }

    /**
     * Update the user's profile information.
     */
    public function update(Request $request, ProfileUpdateData $data, ActionDispatcher $dispatcher): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $previousEmail = (string) $user->email;

        $dispatcher->dispatch(UpdateOwnProfile::class, $user, $data);

        // A new address (not merely new letter case, #648) has a confirmation
        // link on its way; say so instead of a bare "Profile updated.".
        $addressChanged = mb_strtolower($previousEmail) !== mb_strtolower((string) $user->email);

        Inertia::flash('toast', ['type' => 'success', 'message' => $addressChanged
            ? __('Profile updated. We sent a confirmation link to your new address.')
            : __('Profile updated.')]);

        return to_route('profile.edit');
    }

    /**
     * Switch the console's plain-key shortcuts on or off (D-SRC-13, #677).
     */
    public function updateShortcuts(Request $request, ConsoleShortcutsData $data, ActionDispatcher $dispatcher): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $dispatcher->dispatch(SetConsoleShortcuts::class, $user, $data->enabled);

        Inertia::flash('toast', ['type' => 'success', 'message' => $data->enabled
            ? __('Keyboard shortcuts are on.')
            : __('Keyboard shortcuts are off.')]);

        return to_route('profile.edit');
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(ProfileDeleteRequest $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        // Logged out first: logout() cycles the remember token and saves the
        // row, which must still exist then. The deletion then runs as the
        // person it deletes (addendum Task 2 ruling 2).
        Auth::logout();

        $dispatcher->as(Actor::fromPrincipal($user))->dispatch(DeleteOwnAccount::class, $user);

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
