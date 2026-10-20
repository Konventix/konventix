<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Konventix\Identity\Actions\CopySteamAvatar;
use Konventix\Identity\Actions\RemoveMembershipImage;
use Konventix\Identity\Actions\SetMembershipImage;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * The member's avatar and banner for the current brand (ADR-0051 §1) —
 * upload and removal, one action per image kind, both driven by
 * {@see SetMembershipImage} and {@see RemoveMembershipImage}; `copySteam` pulls the avatar from a linked
 * Steam identity instead of an uploaded file, driven by
 * {@see CopySteamAvatar}.
 */
final class MembershipImageController
{
    public function storeAvatar(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        return $this->store($request, $dispatcher, 'avatar', 5120);
    }

    public function copySteam(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(CopySteamAvatar::class, $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile image updated.')]);

        return to_route('profile.edit');
    }

    public function destroyAvatar(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        return $this->destroy($request, $dispatcher, 'avatar');
    }

    public function storeBanner(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        return $this->store($request, $dispatcher, 'banner', 10240);
    }

    public function destroyBanner(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        return $this->destroy($request, $dispatcher, 'banner');
    }

    private function store(Request $request, ActionDispatcher $dispatcher, string $kind, int $maxKilobytes): RedirectResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', "max:{$maxKilobytes}", 'mimes:jpg,jpeg,png,gif,webp'],
        ]);

        $dispatcher->dispatch(SetMembershipImage::class, $request->user(), $kind, $validated['file']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile image updated.')]);

        return to_route('profile.edit');
    }

    private function destroy(Request $request, ActionDispatcher $dispatcher, string $kind): RedirectResponse
    {
        $dispatcher->dispatch(RemoveMembershipImage::class, $request->user(), $kind);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile image updated.')]);

        return to_route('profile.edit');
    }
}
