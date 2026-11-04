<?php

declare(strict_types=1);

namespace Konventix\Identity\Listeners;

use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Log;
use Konventix\Identity\Mail\AuthMailer;
use Konventix\Identity\Models\User;

/**
 * ADR-0048 point 5: the welcome that follows the first verification.
 * `Verified` carries only the account — no brand — so the brand this welcome
 * addresses is resolved the same way `AuthMailer`'s other sends resolve one:
 * the ambient `BrandContext` (the signed link was followed on a brand host,
 * the ordinary path) falling back to the account's first brand membership.
 * A user with neither is skipped with a log rather than guessed at.
 *
 * #648: only the account's FIRST confirmation is welcomed. A confirmation of
 * a changed address (profile form, console, mandatory change) gets
 * `identity.email-changed` instead — "welcome, your account is confirmed"
 * read as if a second account had been opened. Which one it is, is read off
 * `email_first_verified_at`, which `User::booted()` stamps once:
 *
 * - Fortify's `markEmailAsVerified()` saves this same instance and fires
 *   `Verified` right after, and this listener runs synchronously on it, so
 *   `wasChanged()` still describes the confirming save. If that save wrote
 *   the stamp (`wasChanged('email_first_verified_at')`), this is the first
 *   confirmation.
 * - If it wrote `email_verified_at` but found the stamp already there, the
 *   account had a confirmed address before this one: an address change.
 * - When the instance no longer describes the confirming save (re-read, or
 *   saved again before the event), an address change is a stamp that
 *   predates the current `email_verified_at`.
 * - Anything else — no stamp at all, or one equal to `email_verified_at` —
 *   is the first confirmation. Unsure means welcome, the mail every
 *   account got before #648.
 */
final class SendWelcomeOnVerified
{
    public function __construct(private readonly AuthMailer $mailer) {}

    public function handle(Verified $event): void
    {
        /** @var User $user */
        $user = $event->user;

        // #529 (U3): no mail to an address known not to arrive.
        if ($user->isEmailUndeliverable()) {
            return;
        }

        $addressChanged = self::confirmsChangedAddress($user);

        $brandId = $this->mailer->resolveBrandId($user);

        if ($brandId === null) {
            Log::warning(sprintf(
                '%s mail skipped: no brand could be resolved for the account.',
                $addressChanged ? 'Address-changed' : 'Welcome',
            ), [
                'user_id' => $user->id,
            ]);

            return;
        }

        if ($addressChanged) {
            $this->mailer->sendEmailChanged($user, $brandId);

            return;
        }

        $this->mailer->sendWelcome($user, $brandId);
    }

    /**
     * True when the confirmation `Verified` announces is not the account's
     * first one; see the class docblock for the rule.
     */
    private static function confirmsChangedAddress(User $user): bool
    {
        if (! $user->hasConfirmedAnAddressBefore() || $user->wasChanged('email_first_verified_at')) {
            return false;
        }

        if ($user->wasChanged('email_verified_at')) {
            return true;
        }

        $first = $user->email_first_verified_at;
        $current = $user->email_verified_at;

        return $first !== null && $current !== null && $first->lt($current);
    }
}
