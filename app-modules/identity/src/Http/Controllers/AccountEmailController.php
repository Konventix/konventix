<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Konventix\Identity\Actions\SetAccountEmail;
use Konventix\Identity\Data\SetAccountEmailData;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * The POST behind the "set your email address" form that the verification
 * notice shows to a placeholder account (#293) and, since #529, to an account
 * whose address no longer receives mail. The page itself is Fortify's
 * `verification.notice`, branched in `IdentityServiceProvider::
 * configureViews()`; only the submission needs a route of its own.
 */
final class AccountEmailController
{
    public function store(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        // Not a second way to change an address: an account that already has
        // a working one edits it on the profile form, where the change sits
        // beside the rest of the profile and its own guards.
        abort_unless($user->mustChangeEmail(), 403);

        $this->refuseMarkedAddress($user, $request->input('email'));

        $data = SetAccountEmailData::validateAndCreate($request->all());

        $dispatcher->dispatch(SetAccountEmail::class, $user, $data->email);

        return redirect()->route('verification.notice')->with('status', 'verification-link-sent');
    }

    /**
     * The address that just bounced is not a new address (#529). Compared
     * case-insensitively — `Rule::unique` is case-sensitive, so a differently
     * cased copy would otherwise pass. Someone who thinks it works again asks
     * support.
     */
    private function refuseMarkedAddress(User $user, mixed $submitted): void
    {
        if ($user->isEmailUndeliverable()
            && is_string($submitted)
            && mb_strtolower(trim($submitted)) === mb_strtolower($user->email)) {
            throw ValidationException::withMessages([
                'email' => __('That address no longer receives mail. Please enter a different one, or contact support if it works again.'),
            ]);
        }
    }
}
