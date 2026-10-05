<?php

declare(strict_types=1);

namespace Konventix\GameOps\Listeners;

use Konventix\GameOps\Models\PlayerGameAccount;
use Konventix\Identity\Events\UserAnonymized;

/**
 * The second way GameOps learns of an erasure — the first is its GDPR
 * handler. Ungated: a tombstone is a fact about the person, not about
 * whether a brand runs GameOps.
 *
 * Covers player accounts only; other personal data GameOps holds gets its
 * own ungated listener on the same event.
 */
final class ForgetPlayerAccounts
{
    public function handle(UserAnonymized $event): void
    {
        PlayerGameAccount::query()->where('user_id', $event->userId)->delete();
    }
}
