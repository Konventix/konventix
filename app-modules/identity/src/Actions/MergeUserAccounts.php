<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Identity\Actions\Concerns\ActsOnAccounts;
use Konventix\Identity\ConsoleSso\OidcIdentity;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Events\AccountMergeAborted;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Mail\AuthMailer;
use Konventix\Identity\Models\Passkey;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;
use Konventix\Identity\Sessions\SessionRepository;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Combine two accounts that belong to the same person into one (#81): the
 * duplicate a migrated account gets when it signs in with Steam for the
 * first time through a fresh account-creation path rather than being
 * recognised, instead of a password account and a Steam-only account it
 * never got linked to.
 *
 * **Who performs this, and why.** Self-service merging was the first design
 * considered — a person signed into account A names account B, an emailed
 * confirmation link to B's own address proves they also control it, only
 * then does anything move. That is still the right shape for a person to
 * request; it is not what this class does. What it does is what an
 * *operator* runs from the console (`Permission::ManageUsers`, the same
 * capability `UpdateUserAccount`/`LockUserAccount` already require), with
 * the person having asked for it out of band — a support conversation, not
 * a token in this class's own hands. Three things pushed the decision there
 * rather than building the self-service round trip in this slice: it needs
 * no new guest-reachable route, no signed token with its own expiry and
 * replay rules, and no second identity-and-timing-safety review the way
 * password reset already got one — all real surface for a feature whose
 * failure mode is unrecoverable. An operator who can already see both
 * accounts' details side by side is a materially smaller trust boundary
 * than a same-origin token mailed to an address anybody could have typed
 * into the "other account" field. `sendAccountMergedClosedNotice()` below is
 * this design's one safety net in place of that proof-of-control step: both
 * addresses hear about the merge the moment it happens, so a mistaken one
 * surfaces fast rather than silently.
 *
 * **Which account survives.** Whichever one this method is called *on* —
 * the operator opens the account they have decided should be kept and
 * names the other one by its address. There is no automatic "richer
 * account wins" heuristic; an operator's judgment decides, the same as
 * locking does.
 *
 * **What moves (#285).** Identity moves the closed account's
 * `SocialIdentity` and `Passkey` rows itself (refused when both accounts hold the same
 * provider) and clears its credentials — see `AccountState::Merged`'s
 * docblock for why that is a narrower scrub than GDPR anonymization's.
 * Everything else the person holds moves through `AccountsMerged`, which is
 * dispatched *inside* this transaction: every module's
 * `Move<Module>DataOnAccountsMerged` listener runs in it, so one listener
 * that throws rolls the merge back and nothing is half-moved. What waits for
 * the commit goes through `Platform\Accounts\AfterMergeCommit`, which reports a failure
 * instead of turning a committed merge into a 500. After the commit the
 * closed account's sessions are destroyed (see `handle()`). Identity's
 * own listener moves brand memberships and role assignments. What stays is
 * listed in Identity's SPEC.md ("Account merge"): actor and audit columns,
 * invoices and credit notes, messaging suppressions, open data-subject
 * requests (flagged).
 *
 * **The report.** A fresh `AccountMergeReport` is bound for the duration of
 * the transaction; listeners write counts and conflicts into it, the
 * console shows it, and `AccountsMerged::auditEntry()` records its counts.
 * `preview()` runs the very same code in dry-run mode inside a transaction
 * that is always rolled back, and sends no mail.
 *
 * **The closed account's email address, name and username** stay on the
 * tombstone row: the address stays reserved (nobody can register it out
 * from under the real owner the way an anonymized account's freed handle is
 * guarded against, ADR-0051 §9's same concern), and the row stays a legible
 * audit trail instead of a scrubbed tombstone.
 */
final class MergeUserAccounts implements AuthorizesRows, AuthorizingAction
{
    use ActsOnAccounts;

    public static function capability(): BackedEnum
    {
        return Permission::ManageUsers;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnAccounts($actor, $arguments);
    }

    public function __construct(
        private readonly AuthMailer $mailer,
        private readonly SessionRepository $sessions,
    ) {}

    /**
     * @throws ValidationException when the two accounts cannot be merged as asked
     */
    public function handle(User $survivor, string $otherEmail, User $performedBy): AccountMergeReport
    {
        [$report, $closed] = $this->mergeOnce($survivor, $otherEmail, $performedBy);

        // The closed account must not stay signed in: every session it still
        // has would act as an empty `Merged` user, and whatever it wrote
        // would be stranded on an account no merge can ever move again. Its
        // remember-me token was cleared in the transaction. Reported, never
        // thrown, like every step after the commit.
        rescue(fn () => $this->sessions->revokeOthers($closed, ''), report: true);

        // Outside the transaction: a courtesy receipt is not a reason to
        // roll the merge back if Messaging cannot be reached, and
        // AuthMailer already swallows its own failures (`logSkipped`).
        $this->mailer->sendAccountMergedSurvivorNotice($survivor, $closed->email);
        $this->mailer->sendAccountMergedClosedNotice($closed, $survivor->email);

        return $report;
    }

    /**
     * What `handle()` would move and where it would collide, without moving
     * anything: the same transaction body and the same listeners, rolled
     * back unconditionally. Sends no mail.
     *
     * @throws ValidationException exactly where `handle()` would
     */
    public function preview(User $survivor, string $otherEmail, User $performedBy): AccountMergeReport
    {
        $report = new AccountMergeReport(dryRun: true);

        DB::beginTransaction();

        try {
            $this->collecting($report, fn (): User => $this->merge($survivor, $otherEmail, $performedBy));
        } catch (UniqueConstraintViolationException) {
            throw $this->concurrentWrite();
        } finally {
            DB::rollBack();
        }

        return $report;
    }

    /**
     * The merge transaction, run again once when a concurrent write for the
     * surviving account hits a unique index between a listener's conflict
     * check and its update (#432). On PostgreSQL a failed statement poisons
     * the transaction, so the catch sits outside it: the whole attempt has
     * rolled back and the second one sees the other write and resolves it as
     * a conflict. A second failure aborts with a readable message and an
     * audit entry; nothing was moved either time.
     *
     * @return array{0: AccountMergeReport, 1: User}
     *
     * @throws ValidationException
     */
    private function mergeOnce(User $survivor, string $otherEmail, User $performedBy): array
    {
        for ($attempt = 1; ; $attempt++) {
            $report = new AccountMergeReport;

            try {
                $closed = $this->collecting($report, fn (): User => DB::transaction(
                    fn (): User => $this->merge($survivor, $otherEmail, $performedBy),
                ));

                return [$report, $closed];
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt === 1) {
                    continue;
                }

                report($exception);

                $other = User::query()->where('email', $otherEmail)->first();

                event(new AccountMergeAborted(
                    survivingUserId: $survivor->getKey(),
                    mergedUserId: $other?->getKey(),
                    performedByUserId: $performedBy->getKey(),
                    reason: 'unique_violation',
                ));

                throw $this->concurrentWrite();
            }
        }
    }

    private function concurrentWrite(): ValidationException
    {
        return ValidationException::withMessages([
            'email' => [__('One of the accounts changed while it was being merged. Nothing was moved - try again.')],
        ]);
    }

    /**
     * Bind `$report` for the duration of `$run`, so the listeners of the
     * `AccountsMerged` dispatch inside it write into this merge's report.
     *
     * @template T
     *
     * @param  Closure(): T  $run
     * @return T
     */
    private function collecting(AccountMergeReport $report, Closure $run): mixed
    {
        app()->instance(AccountMergeReport::class, $report);

        try {
            return $run();
        } finally {
            app()->forgetInstance(AccountMergeReport::class);
        }
    }

    /**
     * System actors and requests outside a resolved console reach every
     * account. #747: an API token is neither, so it reaches only what a
     * resolved scope reaches (a merge is not on the API today; this keeps it
     * closed if it ever is).
     */
    private function closedAccountReachable(User $other): bool
    {
        $actor = app(ActorContext::class)->current();
        $scope = app(ConsoleScope::class);

        if ($actor !== null && $actor->type === ActorType::ApiToken) {
            return $scope->isResolved() && $this->accountInScope($other, $scope);
        }

        if ($actor === null || $actor->type !== ActorType::User || ! $scope->isResolved()) {
            return true;
        }

        return $this->accountInScope($other, $scope);
    }

    private function merge(User $survivor, string $otherEmail, User $performedBy): User
    {
        $other = User::query()->where('email', $otherEmail)->first();

        if (! $other instanceof User) {
            throw ValidationException::withMessages([
                'email' => [__('No account was found with that address.')],
            ]);
        }

        // The account a merge would close is named by address, so it needs
        // the same tie test as the survivor (#370, step-5 R54). Out of reach
        // answers like an unknown address, so the form is no oracle for
        // accounts of other brands.
        if (! $this->closedAccountReachable($other)) {
            throw ValidationException::withMessages([
                'email' => [__('No account was found with that address.')],
            ]);
        }

        if ($other->is($survivor)) {
            throw ValidationException::withMessages([
                'email' => [__('That is this account — name the other one to merge in.')],
            ]);
        }

        if (in_array($other->state, [AccountState::Anonymized, AccountState::Merged], true)) {
            throw ValidationException::withMessages([
                'email' => [__('That account cannot be merged — it has already been anonymized or merged.')],
            ]);
        }

        if ($survivor->state !== AccountState::Active) {
            throw ValidationException::withMessages([
                'email' => [__('Only an active account can absorb a merge.')],
            ]);
        }

        // Locked together in ascending id order regardless of which is
        // the survivor and which is the one named: two operators
        // merging the same pair from opposite ends must not deadlock
        // each other over which row each transaction locked first.
        $locked = User::query()
            ->whereIn('id', [$survivor->getKey(), $other->getKey()])
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $survivor = $locked->get($survivor->getKey()) ?? $survivor;
        $other = $locked->get($other->getKey()) ?? $other;

        $movingProviders = SocialIdentity::query()
            ->where('user_id', $other->getKey())
            ->pluck('provider');

        $conflicting = SocialIdentity::query()
            ->where('user_id', $survivor->getKey())
            ->whereIn('provider', $movingProviders)
            ->pluck('provider');

        if ($conflicting->isNotEmpty()) {
            throw ValidationException::withMessages([
                'email' => [__('Both accounts have :provider connected — disconnect one before merging.', [
                    'provider' => self::providerLabel((string) $conflicting->first()),
                ])],
            ]);
        }

        SocialIdentity::query()->where('user_id', $other->getKey())->update(['user_id' => $survivor->getKey()]);

        // A passkey is a sign-in method like a social identity, so it moves
        // too. `credential_id` is unique across every account and the row
        // keeps it, so the move cannot collide.
        app(AccountMergeReport::class)->record('identity', 'Passkeys', Passkey::query()
            ->where('user_id', $other->getKey())
            ->update(['user_id' => $survivor->getKey()]));

        $other->forceFill([
            'state' => AccountState::Merged,
            'merged_into_user_id' => $survivor->getKey(),
            'password' => null,
            'remember_token' => null,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        $report = app(AccountMergeReport::class);
        $report->beginListeners();

        event(new AccountsMerged(
            survivingUserId: $survivor->getKey(),
            mergedUserId: $other->getKey(),
            performedByUserId: $performedBy->getKey(),
            mergedAt: now()->toIso8601String(),
        ));

        // What waited for every module's listener (the crew badge behind a
        // shift that stays on the closed account), still in the transaction.
        $report->finishListeners();

        return $other;
    }

    /** The name a person knows a sign-in method by: single sign-on is "Single Sign-On", not its provider key. */
    private static function providerLabel(string $provider): string
    {
        return $provider === OidcIdentity::PROVIDER ? 'Single Sign-On' : ucfirst($provider);
    }
}
