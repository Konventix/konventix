<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Operations;

use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Konventix\Identity\Actions\LockUserAccount;
use Konventix\Identity\Actions\UpdateUserAccount;
use Konventix\Identity\Data\AdminUpdateUserData;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Models\User;

/**
 * Identity on the demo brand: one locked account and a pair of accounts that
 * look like the same person, for the console's user list, its lock and
 * unlock buttons and its merge card with the preview.
 *
 * The third thing STORY.md and the brief ask for, an account whose address
 * bounced, is {@see OperationsMessaging::bounces()}: the real hard bounce
 * suppresses the address and Identity's own listener marks the account
 * (member 098) undeliverable, which is the only honest way to get that mark
 * with its notice.
 *
 * All three are bulk members, not new accounts: the foundation owns the
 * showcase accounts, a re-run tops up exactly the missing members by their
 * address, and a changed address would make it create them again. So the
 * lock, the rename and the bounce touch state and names, never an address.
 * Run last (`finish()`), after every slice has used the members it needs.
 */
final class OperationsIdentity
{
    /** The locked account: member 131. */
    public const int LOCKED_MEMBER = 131;

    /** The pair: member 007 keeps its name, member 047 is renamed to match it. */
    public const int MERGE_FIRST = 7;

    public const int MERGE_SECOND = 47;

    public const string LOCK_REASON = 'Wiederholte Verstöße gegen die Hausordnung (Beispiel für ein gesperrtes Konto)';

    public function finish(ShowcaseContext $context): void
    {
        $this->lock($context);
        $this->mergePair($context);
    }

    /**
     * Locks the account. A locked account is the demo: it is locked again
     * when somebody who practised the unlock button runs the seed anew
     * (nothing records an unlock, so there is no marker to respect), and
     * left alone while it is locked, anonymised or merged.
     */
    private function lock(ShowcaseContext $context): void
    {
        /** @var User|null $member */
        $member = $context->members()->get(self::LOCKED_MEMBER - 1);

        if ($member === null || $member->state !== AccountState::Active) {
            return;
        }

        $context->as('identity')->dispatch(LockUserAccount::class, $member, self::LOCK_REASON);
    }

    /**
     * Two accounts, one person: the second is renamed to the first one's
     * name (the console's merge card finds both when you type it, and the
     * preview lists what would move). Only the name changes; both keep their
     * own username and address.
     */
    private function mergePair(ShowcaseContext $context): void
    {
        /** @var User|null $first */
        $first = $context->members()->get(self::MERGE_FIRST - 1);
        /** @var User|null $second */
        $second = $context->members()->get(self::MERGE_SECOND - 1);

        if ($first === null || $second === null || $second->name === $first->name || $second->state !== AccountState::Active) {
            return;
        }

        $context->as('identity')->dispatch(UpdateUserAccount::class, $second, new AdminUpdateUserData(
            name: $first->name,
            email: $second->email,
            locale: $second->locale,
            timezone: $second->timezone,
        ));
    }
}
