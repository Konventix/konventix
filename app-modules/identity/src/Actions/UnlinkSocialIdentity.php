<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Identity\Actions\Concerns\ActsOnOwnAccount;
use Konventix\Identity\ConsoleSso\OidcIdentity;
use Konventix\Identity\Events\SocialIdentityUnlinked;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Detach a provider identity from an account.
 *
 * The whole reason this is an Action and not a `delete()` call in a controller
 * is the lockout guard below.
 *
 * Step 5 (R52): the account holder unlinks for themselves.
 */
final class UnlinkSocialIdentity implements AuthorizesRows, AuthorizingAction
{
    use ActsOnOwnAccount;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->isOwnAccount($actor, $arguments);
    }

    /**
     * @throws ValidationException when unlinking would leave no way into the account
     */
    public function handle(User $user, string $provider): void
    {
        // #534: the console's OIDC identity is not a brand-facing way in. It
        // is shown read-only on the console user page and removed only there
        // (`UnlinkConsoleOidcIdentity`); a brand page cannot touch it.
        if ($provider === OidcIdentity::PROVIDER) {
            return;
        }

        DB::transaction(function () use ($user, $provider): void {
            /** @var SocialIdentity|null $identity */
            $identity = $user->socialIdentities()
                ->where('provider', $provider)
                ->lockForUpdate()
                ->first();

            if ($identity === null) {
                return;
            }

            $this->refuseIfLastWayIn($user, $provider);

            $identity->delete();

            event(new SocialIdentityUnlinked(
                userId: (string) $user->getKey(),
                provider: $provider,
            ));
        });
    }

    /**
     * An account reached only through one provider, with no password to fall
     * back on, would become unreachable the moment that provider is unlinked —
     * and unreachable permanently, because password reset delivers to an
     * address the person can no longer prove they own by logging in.
     *
     * So the last way in is not removable. The person sets a password first;
     * the screen says so.
     *
     * @throws ValidationException
     */
    private function refuseIfLastWayIn(User $user, string $provider): void
    {
        if ($user->hasPassword()) {
            return;
        }

        // The console's OIDC identity opens no brand host, so it is not
        // "another way in" for this rule (#534).
        $others = $user->socialIdentities()
            ->where('provider', '!=', $provider)
            ->where('provider', '!=', OidcIdentity::PROVIDER)
            ->count();

        if ($others > 0) {
            return;
        }

        throw ValidationException::withMessages([
            'provider' => [__('Set a password first — this is the only way into your account.')],
        ]);
    }
}
