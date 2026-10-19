<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\ConsoleSso\ConsoleOidcOutcome;
use Konventix\Identity\ConsoleSso\ConsoleOidcSignInResult;
use Konventix\Identity\ConsoleSso\OidcIdentity;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Events\ConsoleOidcIdentityLinked;
use Konventix\Identity\Events\UserCreatedByOidc;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\UsernameGenerator;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Spatie\Permission\PermissionRegistrar;

/**
 * Turns a verified OIDC identity into a console account (#534, spec §4):
 * find it by subject, else link it by a verified address, else create it —
 * only when the groups map to at least one role — then sync the roles OIDC
 * owns (`SyncConsoleOidcRoles`). Locked, anonymised and merged accounts are
 * refused before anything is linked or synced.
 *
 * System-only: the callback dispatches it as `identity:console-oidc`; no
 * person may run it. Logging in, and the console-access check after the
 * sync, are the controller's (HTTP).
 */
final class SignInWithConsoleOidc implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public const string ACTOR = 'identity:console-oidc';

    public function __construct(
        private readonly SyncConsoleOidcRoles $sync,
        private readonly UsernameGenerator $usernames,
    ) {}

    public function handle(OidcIdentity $identity): ConsoleOidcSignInResult
    {
        try {
            return $this->signIn($identity);
        } catch (UniqueConstraintViolationException) {
            // A concurrent sign-in or registration took the address or the
            // subject between our check and our insert. The transaction is
            // rolled back (nothing half-linked); the person tries again and
            // finds what the other request wrote. Never a 500.
            return ConsoleOidcSignInResult::refused(ConsoleOidcOutcome::AddressConflict);
        }
    }

    /**
     * Caught outside the transaction: on PostgreSQL a failed statement
     * poisons the transaction it ran in.
     */
    private function signIn(OidcIdentity $identity): ConsoleOidcSignInResult
    {
        return DB::transaction(function () use ($identity): ConsoleOidcSignInResult {
            $linked = $this->linkedAccount($identity);
            $matches = $linked === null ? $this->accountsByVerifiedEmail($identity) : [];

            // An address two accounts share (they differ in case alone) names nobody.
            if (count($matches) > 1) {
                return ConsoleOidcSignInResult::refused(ConsoleOidcOutcome::AddressConflict);
            }

            $user = $linked ?? ($matches[0] ?? null);
            $desired = $this->sync->desiredFor($identity->groups);

            if ($user === null) {
                if ($desired->isEmpty()) {
                    return ConsoleOidcSignInResult::refused(ConsoleOidcOutcome::NoRole);
                }

                if (! $this->creatable($identity)) {
                    return ConsoleOidcSignInResult::refused(ConsoleOidcOutcome::AddressConflict);
                }

                $user = $this->create($identity);
            } elseif ($user->state === AccountState::Locked) {
                return ConsoleOidcSignInResult::refused(ConsoleOidcOutcome::AccountLocked);
            } elseif ($user->state !== AccountState::Active) {
                return ConsoleOidcSignInResult::refused(ConsoleOidcOutcome::AccountClosed);
            } elseif ($linked === null && ! $this->link($user, $identity)) {
                return ConsoleOidcSignInResult::refused(ConsoleOidcOutcome::AddressConflict);
            }

            $this->sync->handle($user, $desired);

            // The role actions drop the cache inside this transaction, where a
            // concurrent request can read the old rows and cache them again:
            // once more when the outermost transaction has committed.
            DB::afterCommit(fn () => app(PermissionRegistrar::class)->forgetCachedPermissions());

            return ConsoleOidcSignInResult::signedIn($user->refresh());
        });
    }

    private function linkedAccount(OidcIdentity $identity): ?User
    {
        /** @var SocialIdentity|null $row */
        $row = SocialIdentity::query()
            ->with('user')
            ->where('provider', OidcIdentity::PROVIDER)
            ->where('provider_user_id', $identity->subjectKey())
            ->lockForUpdate()
            ->first();

        return $row?->user;
    }

    /**
     * Spec §4.2: an unverified address never matches an existing account.
     *
     * @return array<int, User>
     */
    private function accountsByVerifiedEmail(OidcIdentity $identity): array
    {
        if (! $identity->emailVerified || $identity->email === null) {
            return [];
        }

        return User::query()
            ->whereRaw('lower(email) = ?', [mb_strtolower($identity->email)])
            ->lockForUpdate()
            ->get()
            ->all();
    }

    /** R6: a new account needs an address nobody holds yet. */
    private function creatable(OidcIdentity $identity): bool
    {
        return $identity->email !== null
            && ! User::query()->whereRaw('lower(email) = ?', [mb_strtolower($identity->email)])->exists();
    }

    private function create(OidcIdentity $identity): User
    {
        $name = $identity->displayName();

        $user = new User;
        $user->forceFill([
            'name' => $name,
            'email' => mb_strtolower((string) $identity->email),
            'password' => null,
            'username' => $this->usernames->generate($name),
            // ADR-0068 §4: a new account follows the brand until the person chooses.
            'locale' => null,
            // Spec §4.4: confirmed only on the provider's word.
            'email_verified_at' => $identity->emailVerified ? now() : null,
        ])->save();
        $user->refresh();

        $this->attach($user, $identity);

        AfterCommit::dispatch(new UserCreatedByOidc(
            userId: (string) $user->getKey(),
            emailVerified: $identity->emailVerified,
            createdAt: now()->toIso8601String(),
        ));

        return $user;
    }

    /** R6: an account that already holds another subject is never re-pointed. */
    private function link(User $user, OidcIdentity $identity): bool
    {
        // The provider's word about the address is not enough for an account
        // whose own address nobody confirmed: whoever registered it first
        // would be signed in as the staff member.
        if ($user->email_verified_at === null) {
            return false;
        }

        $holdsOne = $user->socialIdentities()
            ->where('provider', OidcIdentity::PROVIDER)
            ->lockForUpdate()
            ->exists();

        if ($holdsOne) {
            return false;
        }

        $this->attach($user, $identity);

        AfterCommit::dispatch(new ConsoleOidcIdentityLinked(userId: (string) $user->getKey()));

        return true;
    }

    /** R7: no `SocialIdentityLinked` — the console identity is not a brand-facing one. */
    private function attach(User $user, OidcIdentity $identity): void
    {
        $user->socialIdentities()->create([
            'provider' => OidcIdentity::PROVIDER,
            'provider_user_id' => $identity->subjectKey(),
            'nickname' => $identity->preferredUsername ?? $identity->name,
            'avatar_url' => null,
            'linked_at' => now(),
        ]);
    }
}
